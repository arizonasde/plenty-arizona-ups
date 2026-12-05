<?php

namespace ArizonaUps\Providers;

use ArizonaUps\Configuration\PluginConfiguration;
use Plenty\Modules\Order\Shipping\ServiceProvider\Services\ShippingServiceProviderService;
use Plenty\Plugin\ServiceProvider;

class ArizonaUpsServiceProvider extends ServiceProvider
{
    public function register()
    {
    }

    public function boot(ShippingServiceProviderService $shippingServiceProviderService)
    {
        $shippingServiceProviderService->registerShippingProvider(
            PluginConfiguration::PLUGIN_NAME,
            ['de' => 'ARIZONAS UPS', 'en' => 'ARIZONAS UPS'],
            [
                'ArizonaUps\\Controllers\\ShippingController@registerShipments',
                'ArizonaUps\\Controllers\\ShippingController@deleteShipments',
                'ArizonaUps\\Controllers\\ShippingController@getLabels',
            ]
        );
    }
}
