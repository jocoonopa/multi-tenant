<?php

declare(strict_types=1);

/*
 * This file is part of the hyn/multi-tenant package.
 *
 * (c) Daniël Klabbers <daniel@klabbers.email>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 *
 * @see https://tenancy.dev
 * @see https://github.com/hyn/multi-tenant
 */

namespace Hyn\Tenancy\Listeners\Auth;

use Hyn\Tenancy\Environment;
use Hyn\Tenancy\Middleware\EnsureSessionBelongsToTenant;
use Illuminate\Auth\Events\Login;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * Records, at login, which website the session belongs to.
 * EnsureSessionBelongsToTenant checks it on every later request.
 */
class BindsSessionToTenant
{
    public function subscribe(Dispatcher $events)
    {
        $events->listen(Login::class, [$this, 'bind']);
    }

    public function bind(Login $event)
    {
        $request = app('request');

        if (! $request->hasSession()) {
            return;
        }

        $request->session()->put(
            EnsureSessionBelongsToTenant::SESSION_KEY,
            EnsureSessionBelongsToTenant::normalize(optional(app(Environment::class)->tenant())->getKey())
        );
    }
}
