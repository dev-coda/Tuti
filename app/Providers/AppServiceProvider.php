<?php

namespace App\Providers;

use App\Models\ContentPage;
use App\Models\Setting;
use Illuminate\Support\ServiceProvider;
use App\Services\MailingService;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void {}

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Initialize mail configuration from database settings
        $mailingService = app(MailingService::class);
        $mailingService->updateMailConfiguration();

        view()->composer('elements.footer', function ($view) {
            $footerContentPages = ContentPage::query()
                ->enabled()
                ->shownInFooter()
                ->orderBy('title')
                ->get();

            $footerContact = [
                'address' => Setting::getByKeyWithDefault(
                    'customer_service_address',
                    'Cra. 67 #1 S-92, Guayabal, Medellín, Guayabal, Medellín, Antioquia'
                ),
                'phone' => Setting::getByKeyWithDefault('customer_service_phone', '44488090'),
                'whatsapp' => Setting::getByKeyWithDefault('customer_service_whatsapp', ''),
                'whatsapp_note' => Setting::getByKeyWithDefault(
                    'customer_service_whatsapp_note',
                    'Número de WhatsApp pendiente de confirmación.'
                ),
            ];

            $view->with([
                'footerContentPages' => $footerContentPages,
                'footerContact' => $footerContact,
            ]);
        });
    }

    //app url

}
