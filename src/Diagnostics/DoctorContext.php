<?php

declare(strict_types=1);

namespace Gulf\Payments\Diagnostics;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;

/**
 * Everything a DoctorRule needs to run: the config repository, the
 * application container (rules resolve whatever service they need — Schedule,
 * the router, GatewayInstallerRegistry, ... — lazily and defensively, since
 * not every app binds every optional service), and whether --prod checks
 * were requested.
 */
final readonly class DoctorContext
{
    public function __construct(
        public ConfigRepository $config,
        public Container $container,
        public bool $prod = false,
    ) {}
}
