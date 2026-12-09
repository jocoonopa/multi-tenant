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

namespace Hyn\Tenancy\Middleware;

use Closure;
use Hyn\Tenancy\Environment;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Drops an authenticated session that was not created on the current tenant.
 *
 * Every tenant of one deployment shares the session cookie name, the APP_KEY and
 * the session store, so a session cookie issued on tenant A can be decrypted and
 * read on tenant B. The user id stored in it would then be resolved against
 * tenant B's database. BindsSessionToTenant stores the website id at login; this
 * middleware compares it on every request and invalidates the session when it
 * belongs to another website, or when it is missing and
 * tenancy.session.allow-unbound-until is unset or has passed.
 *
 * Register it in the web group right after StartSession and before anything
 * that resolves the authenticated user.
 *
 * The session is invalidated and the guards are forgotten before anything is
 * logged: a log processor that reads the authenticated user would otherwise load
 * the foreign user into the guard while the session is still intact, and the
 * guard would keep that user after the session is gone.
 */
class EnsureSessionBelongsToTenant
{
    public const SESSION_KEY = 'tenancy_website_id';

    public function handle(Request $request, Closure $next)
    {
        if (! $request->hasSession() || ! $this->hasAuthenticatedUser($request->session())) {
            return $next($request);
        }

        $session = $request->session();

        $currentWebsiteId = static::normalize(optional(app(Environment::class)->tenant())->getKey());

        if ($session->exists(static::SESSION_KEY)
            && static::normalize($session->get(static::SESSION_KEY)) === $currentWebsiteId) {
            return $next($request);
        }

        if (! $session->exists(static::SESSION_KEY) && $this->allowsUnboundSessions()) {
            return $next($request);
        }

        $context = [
            'reason' => $session->exists(static::SESSION_KEY) ? 'other_website' : 'unbound',
            'session_website_id' => $session->get(static::SESSION_KEY),
            'current_website_id' => $currentWebsiteId,
            'host' => $request->getHost(),
            'path' => $request->path(),
        ];

        $session->invalidate();

        app('auth')->forgetGuards();

        Log::warning('tenancy.session_tenant_mismatch', $context);

        return $next($request);
    }

    /**
     * Website ids are compared as strings so an int stored at login matches the
     * same id read back from a driver that returns keys as strings.
     */
    public static function normalize($websiteId): ?string
    {
        return $websiteId === null ? null : (string) $websiteId;
    }

    /**
     * Sessions created before the binding existed carry no website id. Until the
     * moment in tenancy.session.allow-unbound-until they are let through; after
     * it, or when it is not set (the default), they are dropped.
     */
    protected function allowsUnboundSessions(): bool
    {
        $until = config('tenancy.session.allow-unbound-until');

        if (empty($until)) {
            return false;
        }

        return Carbon::now()->lt(Carbon::parse($until));
    }

    protected function hasAuthenticatedUser(Session $session): bool
    {
        foreach (array_keys($session->all()) as $key) {
            if (Str::startsWith((string) $key, 'login_')) {
                return true;
            }
        }

        return false;
    }
}
