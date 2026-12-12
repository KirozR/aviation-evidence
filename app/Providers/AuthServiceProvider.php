<?php

namespace App\Providers;

use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;
use App\Models\Claim;
use App\Policies\ClaimPolicy;

class AuthServiceProvider extends ServiceProvider
{
    protected $policies = [
        Claim::class => ClaimPolicy::class,
    ];

    public function boot(): void
    {
        $this->registerPolicies();
    }
}
