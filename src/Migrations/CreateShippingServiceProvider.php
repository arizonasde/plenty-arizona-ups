<?php

namespace ArizonaUps\Migrations;

use ArizonaUps\Configuration\PluginConfiguration;
use Plenty\Modules\Order\Shipping\ServiceProvider\Contracts\ShippingServiceProviderRepositoryContract;

class CreateShippingServiceProvider
{
    private $repository;

    public function __construct(ShippingServiceProviderRepositoryContract $repository)
    {
        $this->repository = $repository;
    }

    public function run()
    {
        $this->repository->saveShippingServiceProvider(
            PluginConfiguration::PLUGIN_NAME,
            PluginConfiguration::SHIPPING_PROVIDER
        );
    }
}
