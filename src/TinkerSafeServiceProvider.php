<?php

namespace MohamedLamineTbal\TinkerSafe;

use Illuminate\Support\ServiceProvider;

class TinkerSafeServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->commands([SafeTinkerCommand::class]);
    }
}
