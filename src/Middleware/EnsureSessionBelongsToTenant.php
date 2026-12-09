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
 * belongs to another website, or when it is missing and the unbound grace
 * (tenancy.session.unbound-grace-seconds) is zero or has run out.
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

    public const FIRST_SEEN_KEY = 'tenancy_unbound_first_seen_at';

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

        if (! $session->exists(static::SESSION_KEY) && $this->isWithinUnboundGrace($session)) {
            return $next($request);
        }

        $context = [
            'reason' => $session->exists(static::SESSION_KEY) ? 'other_website' : 'unbound',
            'session_website_id' => $session->get(static::SESSION_KEY),
            'unbound_first_seen_at' => $session->get(static::FIRST_SEEN_KEY),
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
     * Sessions created before the binding existed carry no website id. With
     * tenancy.session.unbound-grace-seconds above zero they are let through,
     * counted from the first request that sees them, until the grace runs out.
     * Zero (the default) drops them immediately.
     */
    protected function isWithinUnboundGrace(Session $session): bool
    {
        $graceSeconds = (int) config('tenancy.session.unbound-grace-seconds', 0);

        if ($graceSeconds <= 0) {
            return false;
        }

        if (! $session->exists(static::FIRST_SEEN_KEY)) {
            $session->put(static::FIRST_SEEN_KEY, time());

            return true;
        }

        return time() - (int) $session->get(static::FIRST_SEEN_KEY) < $graceSeconds;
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
