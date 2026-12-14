<?php

namespace App\Services;

use App\Models\EmailTemplate;
use App\Models\Order;
use App\Models\User;
use App\Models\Contact;
use App\Models\CustomerServiceRequest;
use App\Models\ClientDataUpdateRequest;
use App\Models\Setting;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;
use Exception;

class MailingService
{
    /**
     * Update mail configuration from database settings.
     * Enforces Mailgun when credentials are present; does not force a broken mailer when they are missing.
     */
    public function updateMailConfiguration(): void
    {
        try {
            // Update from address and name
            $fromAddress = Setting::getByKeyWithDefault('mail_from_address', 'noreply@tuti.com');
            $fromName = Setting::getByKeyWithDefault('mail_from_name', 'Tuti');
            Config::set('mail.from.address', $fromAddress);
            Config::set('mail.from.name', $fromName);

            // Configure Mailgun (required)
            // Check if Mailgun packages are available
            $mailgunAvailable = class_exists('Symfony\Component\Mailer\Bridge\Mailgun\Transport\MailgunTransportFactory');

            if (!$mailgunAvailable) {
                Log::error("Mailgun package (symfony/mailgun-mailer) not installed. Email sending will fail.");
                throw new \Exception("Mailgun package not installed. Please install symfony/mailgun-mailer package.");
            }

            $mailgunDomain = Setting::getByKey('mailgun_domain');
            $mailgunSecret = Setting::getByKey('mailgun_secret');
            $mailgunEndpoint = Setting::getByKeyWithDefault('mailgun_endpoint', 'api.mailgun.net');

            if (!$mailgunDomain || !$mailgunSecret) {
                Log::error("Mailgun credentials missing. Domain: " . ($mailgunDomain ? 'set' : 'missing') . ", Secret: " . ($mailgunSecret ? 'set' : 'missing'));
                // Don't force mailgun without credentials — that breaks every subsequent send.
                // Don't throw during bootstrap so the app can still boot.
                return;
            }

            // Force Mailgun only once credentials are available
            Config::set('mail.default', 'mailgun');

            // Configure mail.mailers.mailgun
            Config::set('mail.mailers.mailgun.transport', 'mailgun');
            Config::set('mail.mailers.mailgun.domain', $mailgunDomain);
            Config::set('mail.mailers.mailgun.secret', $mailgunSecret);
            Config::set('mail.mailers.mailgun.endpoint', $mailgunEndpoint);
            Config::set('mail.mailers.mailgun.scheme', 'https');

            // Configure services.mailgun
            Config::set('services.mailgun.domain', $mailgunDomain);
            Config::set('services.mailgun.secret', $mailgunSecret);
            Config::set('services.mailgun.endpoint', $mailgunEndpoint);
            Config::set('services.mailgun.scheme', 'https');

            // Drop any previously resolved mailer so the new credentials are used
            if (app()->bound('mail.manager')) {
                Mail::purge();
            }

            Log::debug('Mailgun configured successfully', [
                'domain' => $mailgunDomain,
                'endpoint' => $mailgunEndpoint,
                'from' => $fromAddress,
            ]);
        } catch (\Exception $e) {
            Log::error("Failed to update mail configuration: " . $e->getMessage());
            // Don't throw during bootstrap - configuration will be checked when actually sending emails
        }
    }

    /**
     * Ensure Mailgun is ready to send. Call before auth / transactional sends.
     *
     * @throws \RuntimeException
     */
    public function ensureConfigured(): void
    {
        $this->updateMailConfiguration();

        if (config('mail.default') !== 'mailgun') {
            throw new \RuntimeException('Mailgun is not configured. Set mailgun_domain and mailgun_secret in Admin > Mailer.');
        }

        if (!config('services.mailgun.domain') || !config('services.mailgun.secret')) {
            throw new \RuntimeException('Mailgun credentials not configured. Set mailgun_domain and mailgun_secret in Admin > Mailer.');
        }
    }

    /**
     * Send email using template
     */
    public function sendTemplateEmail(string $templateSlug, array $data, $recipient = null)
    {
        try {
            // Update mail configuration from database settings
            $this->updateMailConfiguration();

            // Verify Mailgun is properly configured before sending
            $mailDriver = config('mail.default');
            if ($mailDriver !== 'mailgun') {
                Log::error("Mail driver is not set to mailgun. Current driver: {$mailDriver}");
                throw new \Exception("Mailgun is not properly configured. Please configure Mailgun in settings.");
            }

            $mailgunDomain = config('services.mailgun.domain');
            $mailgunSecret = config('services.mailgun.secret');
            if (!$mailgunDomain || !$mailgunSecret) {
                Log::error("Mailgun credentials not configured");
                throw new \Exception("Mailgun credentials not configured. Please set mailgun_domain and mailgun_secret in settings.");
            }

            $template = EmailTemplate::where('slug', $templateSlug)
                ->where('is_active', true)
                ->first();

            if (!$template) {
                Log::warning("Email template not found or inactive: {$templateSlug}");
                return false;
            }

            $processedContent = $template->replaceVariables($data);

            $emailData = [
                'subject' => $processedContent['subject'],
                'body' => $processedContent['body'],
                'template' => $template,
                'data' => $data,
            ];

            // Determine recipient
            if ($recipient) {
                $to = $recipient;
            } elseif (isset($data['customer_email'])) {
                $to = $data['customer_email'];
            } elseif (isset($data['contact_email'])) {
                $to = $data['contact_email'];
            } else {
                Log::error("No recipient email provided for template: {$templateSlug}");
                return false;
            }

            // Filter: Block emails to internal Tuti domains
            if ($this->isInternalTutiEmail($to)) {
                Log::info("Email blocked (internal Tuti domain): {$templateSlug} to {$to}");
                return true; // Return true to allow workflow to continue
            }

            $html = view('emails.database-template', [
                'body' => $processedContent['body'],
                'headerImage' => $template->getHeaderImageUrlForLayout(),
                'footerImage' => $template->getFooterImageUrl(),
                'preheader' => Str::limit(trim(preg_replace('/\s+/', ' ', strip_tags($processedContent['body']))), 140),
            ])->render();

            Mail::html($html, function ($message) use ($emailData, $to) {
                $message->to($to)
                    ->subject($emailData['subject'])
                    ->from(config('mail.from.address'), config('mail.from.name'));
            });

            Log::info("Email sent successfully: {$templateSlug} to {$to}");
            return true;
        } catch (Exception $e) {
            Log::error("Failed to send email: {$templateSlug}", [
                'error' => $e->getMessage(),
                'data' => $data,
            ]);
            return false;
        }
    }

    /**
     * Send order status change email
     */
    public function sendOrderStatusEmail(Order $order, string $newStatus)
    {
        try {
            // Ensure user relationship is loaded
            if (!$order->relationLoaded('user')) {
                $order->load('user');
            }

            if (!$order->user) {
                Log::error("Cannot send order status email - no user for order {$order->id}");
                return false;
            }

            $templateSlug = "order_status_{$newStatus}";

            $data = [
                'order_id' => $order->id,
                'order_status' => $this->getStatusLabel($newStatus),
                'customer_name' => $order->user->name ?? 'Cliente',
                'customer_email' => $order->user->email ?? null,
                'order_total' => number_format($order->total, 2),
                'order_date' => $order->created_at->format('d/m/Y'),
                'delivery_date' => $order->delivery_date ?? 'Pendiente',
                'tracking_url' => route('orders.show', $order->id),
            ];

            if (!$data['customer_email']) {
                Log::error("Cannot send order status email - no customer email for order {$order->id}");
                return false;
            }

            return $this->sendTemplateEmail($templateSlug, $data);
        } catch (\Exception $e) {
            Log::error("Error preparing order status email for order {$order->id}: " . $e->getMessage(), [
                'order_id' => $order->id,
                'status' => $newStatus,
                'trace' => $e->getTraceAsString()
            ]);
            return false;
        }
    }

    /**
     * Send order confirmation email
     */
    public function sendOrderConfirmationEmail(Order $order)
    {
        try {
            // Ensure relationships are loaded
            if (!$order->relationLoaded('products')) {
                $order->load('products.product');
            }
            if (!$order->relationLoaded('user')) {
                $order->load('user');
            }

            $products = $order->products->map(function ($item) {
                if (!$item->product) {
                    Log::warning("OrderProduct {$item->id} has no product relationship loaded");
                    return [
                        'name' => 'Producto no disponible',
                        'quantity' => $item->quantity,
                        'price' => number_format($item->price, 2),
                    ];
                }

                return [
                    'name' => $item->product->name,
                    'quantity' => $item->quantity,
                    'price' => number_format($item->price, 2),
                ];
            })->toArray();

            $data = [
                'order_id' => $order->id,
                'customer_name' => $order->user->name ?? 'Cliente',
                'customer_email' => $order->user->email ?? null,
                'order_total' => number_format($order->total, 2),
                'order_products' => $products,
                'delivery_date' => $order->delivery_date ?? 'Pendiente',
                'order_url' => route('orders.show', $order->id),
            ];

            if (!$data['customer_email']) {
                Log::error("Cannot send order confirmation email - no customer email for order {$order->id}");
                return false;
            }

            return $this->sendTemplateEmail('order_confirmation', $data);
        } catch (\Exception $e) {
            Log::error("Error preparing order confirmation email for order {$order->id}: " . $e->getMessage(), [
                'order_id' => $order->id,
                'trace' => $e->getTraceAsString()
            ]);
            return false;
        }
    }

    /**
     * Send user registration email
     */
    public function sendUserRegistrationEmail(User $user)
    {
        $activationToken = $this->generateActivationToken($user);

        $data = [
            'customer_name' => $user->name,
            'customer_email' => $user->email,
            'activation_link' => route('verification.verify', ['id' => $user->id, 'hash' => sha1($user->email)]),
            'login_url' => route('login'),
        ];

        return $this->sendTemplateEmail('user_registration', $data);
    }

    /**
     * Invite a newly registered client to set their password and start ordering.
     * Uses a password-reset token (set-password link), not the magic-login OTP.
     */
    public function sendClientRegistrationInviteEmail(User $user): bool
    {
        if (User::isInvalidClientEmail($user->email)) {
            Log::info('Skipping client registration invite for invalid/internal email', [
                'user_id' => $user->id,
                'email' => $user->email,
            ]);

            return false;
        }

        try {
            $this->ensureConfigured();

            $token = \Illuminate\Support\Facades\Password::broker()->createToken($user);
            $passwordSetUrl = url(route('password.reset', [
                'token' => $token,
                'email' => $user->email,
            ], false));

            $data = [
                'customer_name' => $user->name ?: $user->business_name ?: 'Cliente',
                'customer_email' => $user->email,
                'password_set_url' => $passwordSetUrl,
                'activation_link' => $passwordSetUrl,
                'login_url' => route('login'),
            ];

            $template = EmailTemplate::where('slug', 'client_registration_invite')
                ->where('is_active', true)
                ->first();

            if ($template) {
                $sent = $this->sendTemplateEmail('client_registration_invite', $data, $user->email);
            } else {
                Log::warning('client_registration_invite template missing; sending built-in fallback', [
                    'user_id' => $user->id,
                ]);
                $sent = $this->sendClientRegistrationInviteFallback($data, $user->email);
            }

            if ($sent && ! $user->must_change_password) {
                $user->forceFill(['must_change_password' => true])->save();
            }

            return (bool) $sent;
        } catch (\Throwable $e) {
            Log::error('Failed to send client registration invite', [
                'user_id' => $user->id,
                'email' => $user->email,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * @param  array{customer_name: string, password_set_url: string, login_url: string}  $data
     */
    private function sendClientRegistrationInviteFallback(array $data, string $to): bool
    {
        if ($this->isInternalTutiEmail($to)) {
            return true;
        }

        $name = e($data['customer_name']);
        $url = e($data['password_set_url']);
        $login = e($data['login_url']);

        $html = <<<HTML
<h2>Hemos recibido tu información de registro en TUTI</h2>
<p>Hola {$name},</p>
<p>Hemos recibido tu información de registro en TUTI. Realiza tu primera compra generando tu contraseña <a href="{$url}" style="color:#EE4E34;font-weight:700;text-decoration:underline;">AQUÍ</a>.</p>
<p>Validamos la información en máximo 24 horas. Recuerda que puedes hacer tu pedido desde este instante.</p>
<p style="text-align:center;margin:28px 0;">
    <a href="{$url}" style="display:inline-block;background-color:#EE4E34;color:#ffffff;padding:14px 28px;text-decoration:none;border-radius:6px;font-weight:700;">Generar mi contraseña</a>
</p>
<p>Una vez realices tu pedido, validaremos la información enviada y activaremos tu pedido. Cuando los documentos sean aprobados, tu pedido cambiará de estado.</p>
<p>Si el botón no funciona, copia y pega este enlace: <a href="{$url}">{$url}</a></p>
<p>También puedes iniciar sesión en <a href="{$login}">{$login}</a>.</p>
HTML;

        Mail::html($html, function ($message) use ($to) {
            $message->to($to)
                ->subject('Bienvenido a TUTI - Genera tu contraseña y realiza tu primera compra')
                ->from(config('mail.from.address'), config('mail.from.name'));
        });

        Log::info("Client registration invite fallback sent to {$to}");

        return true;
    }

    /**
     * Send contact form (interesado) notification to admin.
     *
     * Falls back to a built-in plain notification when the contact_form
     * template is missing, so interesado alerts are never silently dropped.
     */
    public function sendContactFormNotification(Contact $contact)
    {
        $adminEmails = $this->getAdminEmails();

        $personTypeLabel = $contact->person_type === 'juridica' ? 'Jurídica' : 'Natural';

        $data = [
            'contact_name' => $contact->name,
            'contact_email' => $contact->email,
            'contact_phone' => $contact->phone,
            'business_name' => $contact->business_name,
            // city is a legacy string column that shadows the city() relation.
            'city' => $contact->cityName(),
            'department' => $contact->department ?? 'No especificado',
            'nit' => $contact->nit,
            'person_type' => $personTypeLabel,
            'address' => $contact->address ?? 'No especificada',
            'message' => "Nuevo registro de persona {$personTypeLabel}",
            'contact_date' => $contact->created_at->format('d/m/Y H:i'),
        ];

        $attachmentPaths = [];
        if (!empty($contact->documents) && is_array($contact->documents)) {
            foreach ($contact->documents as $docPath) {
                $fullPath = storage_path('app/public/' . $docPath);
                if (file_exists($fullPath)) {
                    $attachmentPaths[] = $fullPath;
                }
            }
        }

        $template = EmailTemplate::where('slug', 'contact_form')->first();
        $useFallback = false;

        if ($template && !$template->is_active) {
            // Never drop interesado alerts because a template was toggled off.
            Log::warning('Interesado notification: contact_form template is deactivated; sending built-in fallback so the alert is not lost.', [
                'contact_id' => $contact->id,
            ]);
            $useFallback = true;
        }

        if (!$template) {
            Log::error('Interesado notification: contact_form email template is missing; sending built-in fallback notification. Run the EmailTemplatesSeeder or create the template in Admin > Plantillas de correo.', [
                'contact_id' => $contact->id,
            ]);
            $useFallback = true;
        }

        $sent = false;
        foreach ($adminEmails as $adminEmail) {
            $ok = (! $useFallback && $template)
                ? $this->sendTemplateEmailWithAttachments('contact_form', $data, $adminEmail, $attachmentPaths, true)
                : $this->sendFallbackContactNotification($data, $adminEmail, $attachmentPaths);

            if ($ok) {
                $sent = true;
            }
        }

        if (!$sent) {
            Log::error('Interesado notification could not be delivered to any recipient.', [
                'contact_id' => $contact->id,
                'recipients' => $adminEmails,
            ]);
        }

        return $sent;
    }

    /**
     * Built-in interesado notification used when the contact_form template
     * does not exist in the database.
     */
    private function sendFallbackContactNotification(array $data, string $recipient, array $attachmentPaths = []): bool
    {
        try {
            $this->updateMailConfiguration();

            $rows = [
                'Nombre' => $data['contact_name'] ?? '',
                'Email' => $data['contact_email'] ?? '',
                'Teléfono' => $data['contact_phone'] ?? '',
                'Empresa' => $data['business_name'] ?? '',
                'Tipo de persona' => $data['person_type'] ?? '',
                'NIT' => $data['nit'] ?? '',
                'Ciudad' => $data['city'] ?? '',
                'Departamento' => $data['department'] ?? '',
                'Dirección' => $data['address'] ?? '',
                'Fecha de registro' => $data['contact_date'] ?? '',
            ];

            $body = '<h2>Nuevo interesado registrado</h2><p>Se ha registrado un nuevo interesado en el sitio web.</p><table>';
            foreach ($rows as $label => $value) {
                $body .= '<tr><td><strong>' . e($label) . '</strong></td><td>' . e((string) $value) . '</td></tr>';
            }
            $body .= '</table><p style="color:#6b7280;font-size:13px;">Este es un mensaje automático del sistema de Tuti.</p>';

            $html = view('emails.database-template', [
                'body' => $body,
                'headerImage' => null,
                'footerImage' => null,
                'preheader' => 'Nuevo interesado registrado - ' . ($data['contact_name'] ?? ''),
            ])->render();

            $subject = 'Nuevo interesado registrado - ' . ($data['contact_name'] ?? '');

            Mail::html($html, function ($message) use ($recipient, $subject, $attachmentPaths) {
                $message->to($recipient)
                    ->subject($subject)
                    ->from(config('mail.from.address'), config('mail.from.name'));

                foreach ($attachmentPaths as $path) {
                    $message->attach($path);
                }
            });

            Log::info("Fallback interesado notification sent to {$recipient}");

            return true;
        } catch (\Exception $e) {
            Log::error('Failed to send fallback interesado notification', [
                'recipient' => $recipient,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Send a template email with optional file attachments.
     */
    public function sendTemplateEmailWithAttachments(
        string $templateSlug,
        array $data,
        $recipient,
        array $attachmentPaths = [],
        bool $allowInternalRecipient = false
    ) {
        try {
            $this->updateMailConfiguration();

            $template = \App\Models\EmailTemplate::where('slug', $templateSlug)
                ->where('is_active', true)
                ->first();

            if (!$template) {
                Log::warning("Email template not found or inactive: {$templateSlug}");
                return false;
            }

            $processedContent = $template->replaceVariables($data);

            if (!$allowInternalRecipient && $this->isInternalTutiEmail($recipient)) {
                Log::info("Email blocked (internal Tuti domain): {$templateSlug} to {$recipient}");
                return true;
            }

            $html = view('emails.database-template', [
                'body' => $processedContent['body'],
                'headerImage' => $template->getHeaderImageUrlForLayout(),
                'footerImage' => $template->getFooterImageUrl(),
                'preheader' => Str::limit(trim(preg_replace('/\s+/', ' ', strip_tags($processedContent['body']))), 140),
            ])->render();

            Mail::html($html, function ($message) use ($processedContent, $recipient, $attachmentPaths) {
                $message->to($recipient)
                    ->subject($processedContent['subject'])
                    ->from(config('mail.from.address'), config('mail.from.name'));

                foreach ($attachmentPaths as $path) {
                    $message->attach($path);
                }
            });

            Log::info("Email with attachments sent: {$templateSlug} to {$recipient}, attachments: " . count($attachmentPaths));
            return true;
        } catch (\Exception $e) {
            Log::error("Failed to send email with attachments: {$templateSlug}", [
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Send customer service PQRS notification.
     */
    public function sendCustomerServiceRequestNotification(CustomerServiceRequest $request): bool
    {
        try {
            $this->updateMailConfiguration();

            $recipient = 'servicliente@tronex.com';
            $subject = 'Nuevo PQRS Servicio al Cliente - ' . $request->request_type_label;

            $html = view('emails.customer-service-pqrs', [
                'request' => $request,
            ])->render();

            Mail::html($html, function ($message) use ($recipient, $subject) {
                $message->to($recipient)
                    ->subject($subject)
                    ->from(config('mail.from.address'), config('mail.from.name'));
            });

            Log::info('Customer service PQRS email sent', [
                'request_id' => $request->id,
                'recipient' => $recipient,
            ]);

            return true;
        } catch (\Throwable $e) {
            Log::error('Failed to send customer service PQRS email', [
                'request_id' => $request->id ?? null,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Notify Tronex admin about a client data update request submitted by a seller.
     */
    public function sendClientDataUpdateNotification(ClientDataUpdateRequest $updateRequest): bool
    {
        try {
            $this->updateMailConfiguration();

            $recipient = 'administradorbdtat@tronex.com';
            $subject = 'Actualización de datos de cliente - ' . ($updateRequest->business_name ?: $updateRequest->name ?: $updateRequest->document);

            $updateRequest->loadMissing(['seller:id,name,email', 'client:id,name,document,account_num', 'zone:id,code']);

            $html = view('emails.client-data-update', [
                'updateRequest' => $updateRequest,
            ])->render();

            Mail::html($html, function ($message) use ($recipient, $subject) {
                $message->to($recipient)
                    ->subject($subject)
                    ->from(config('mail.from.address'), config('mail.from.name'));
            });

            Log::info('Client data update email sent', [
                'request_id' => $updateRequest->id,
                'recipient' => $recipient,
            ]);

            return true;
        } catch (\Throwable $e) {
            Log::error('Failed to send client data update email', [
                'request_id' => $updateRequest->id ?? null,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * Get status label for order status
     */
    private function getStatusLabel(string $status)
    {
        $labels = [
            'pending' => 'Pendiente',
            'processed' => 'Procesado',
            'shipped' => 'Enviado',
            'delivered' => 'Entregado',
            'cancelled' => 'Cancelado',
        ];

        return $labels[$status] ?? ucfirst($status);
    }

    /**
     * Generate activation token for user
     */
    private function generateActivationToken(User $user)
    {
        // Generate a secure token for email verification
        return hash_hmac('sha256', $user->email . $user->created_at, config('app.key'));
    }

    /**
     * Get admin email addresses for interesados/contact form notifications.
     *
     * Configured in Admin > Configuraciones > Mailer (setting
     * interesados_admin_email, comma-separated). When not configured, falls
     * back to the mail from-address so notifications still reach a mailbox
     * the business controls, and logs loudly so it gets configured.
     */
    private function getAdminEmails()
    {
        $adminEmail = Setting::getByKey('interesados_admin_email');

        if (!empty($adminEmail)) {
            // Support multiple emails (comma-separated) or single email
            $emails = array_map('trim', explode(',', $adminEmail));
            $emails = array_values(array_filter($emails, function ($email) {
                return filter_var($email, FILTER_VALIDATE_EMAIL);
            }));

            if (!empty($emails)) {
                return $emails;
            }

            Log::error("Setting interesados_admin_email contains no valid email addresses: '{$adminEmail}'. Fix it in Configuraciones > Mailer.");
        } else {
            Log::warning('Setting interesados_admin_email is not configured; interesado notifications will use the fallback recipient. Set it in Configuraciones > Mailer.');
        }

        $fallback = Setting::getByKey('mail_from_address');
        if (!empty($fallback) && filter_var($fallback, FILTER_VALIDATE_EMAIL)) {
            return [$fallback];
        }

        return ['admin@tuti.com'];
    }

    /**
     * Check if email is an internal Tuti domain
     * Blocks emails to @tuti, @tuti.com, @tuti.com.co
     */
    private function isInternalTutiEmail(string $email): bool
    {
        $email = strtolower(trim($email));

        $internalDomains = [
            '@tuti',
            '@tuti.com',
            '@tuti.com.co'
        ];

        foreach ($internalDomains as $domain) {
            if (str_ends_with($email, $domain)) {
                return true;
            }
        }

        return false;
    }
}
