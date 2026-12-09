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

namespace Hyn\Tenancy\Tests\Middleware;

use Hyn\Tenancy\Middleware\EnsureSessionBelongsToTenant;
use Hyn\Tenancy\Tests\Test;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class EnsureSessionBelongsToTenantTest extends Test
{
    const RESPONSE = 'ok';

    const LOGIN_KEY = 'login_web_59ba36addc2b2f9401580f014c7f58ea4e30989d';

    protected function duringSetUp(Application $app)
    {
        $this->setUpHostnames(true);

        $this->setUpWebsites(true, true);

        $this->activateTenant();
    }

    /**
     * @test
     */
    public function login_binds_session_to_current_website()
    {
        $request = $this->requestWithSession([]);

        $this->app->instance('request', $request);

        event(new Login('web', new GenericUser(['id' => 1]), false));

        $this->assertSame(
            (string) $this->website->getKey(),
            $request->session()->get(EnsureSessionBelongsToTenant::SESSION_KEY)
        );
    }

    /**
     * @test
     */
    public function login_without_session_is_ignored()
    {
        $request = Request::create('http://local.testing/');

        $this->app->instance('request', $request);

        event(new Login('api', new GenericUser(['id' => 1]), false));

        $this->assertFalse($request->hasSession());
    }

    /**
     * @test
     */
    public function session_bound_to_current_website_is_kept()
    {
        $request = $this->requestWithSession([
            self::LOGIN_KEY => 1,
            EnsureSessionBelongsToTenant::SESSION_KEY => (string) $this->website->getKey(),
        ]);

        $this->assertSame(static::RESPONSE, $this->runMiddleware($request));

        $this->assertSame(1, $request->session()->get(self::LOGIN_KEY));
    }

    /**
     * @test
     */
    public function session_bound_to_int_website_id_is_kept()
    {
        $request = $this->requestWithSession([
            self::LOGIN_KEY => 1,
            EnsureSessionBelongsToTenant::SESSION_KEY => (int) $this->website->getKey(),
        ]);

        $this->runMiddleware($request);

        $this->assertSame(1, $request->session()->get(self::LOGIN_KEY));
    }

    /**
     * @test
     */
    public function session_bound_to_another_website_is_invalidated()
    {
        Log::spy();

        $request = $this->requestWithSession([
            self::LOGIN_KEY => 1,
            EnsureSessionBelongsToTenant::SESSION_KEY => (string) ($this->website->getKey() + 1000),
        ]);

        $this->assertSame(static::RESPONSE, $this->runMiddleware($request));

        $this->assertFalse($request->session()->exists(self::LOGIN_KEY));

        Log::shouldHaveReceived('warning')->once()->withArgs(function ($message, $context) {
            return $message === 'tenancy.session_tenant_mismatch' && $context['reason'] === 'other_website';
        });
    }

    /**
     * @test
     */
    public function user_resolved_before_invalidation_is_not_kept()
    {
        $request = $this->requestWithSession([
            self::LOGIN_KEY => 1,
            EnsureSessionBelongsToTenant::SESSION_KEY => (string) ($this->website->getKey() + 1000),
        ]);

        Auth::guard()->setUser(new GenericUser(['id' => 1]));

        $this->app->instance('request', $request);

        $this->runMiddleware($request);

        $this->assertNull(Auth::guard()->user());
    }

    /**
     * @test
     */
    public function authenticated_session_without_binding_is_invalidated()
    {
        Log::spy();

        $request = $this->requestWithSession([
            self::LOGIN_KEY => 1,
        ]);

        $this->runMiddleware($request);

        $this->assertFalse($request->session()->exists(self::LOGIN_KEY));

        Log::shouldHaveReceived('warning')->once()->withArgs(function ($message, $context) {
            return $message === 'tenancy.session_tenant_mismatch' && $context['reason'] === 'unbound';
        });
    }

    /**
     * @test
     */
    public function unbound_session_within_grace_is_kept_and_stamped()
    {
        config(['tenancy.session.unbound-grace-seconds' => 3600]);

        $request = $this->requestWithSession([
            self::LOGIN_KEY => 1,
        ]);

        $this->runMiddleware($request);

        $this->assertSame(1, $request->session()->get(self::LOGIN_KEY));

        $this->assertIsInt($request->session()->get(EnsureSessionBelongsToTenant::FIRST_SEEN_KEY));

        $this->assertFalse($request->session()->exists(EnsureSessionBelongsToTenant::SESSION_KEY));
    }

    /**
     * @test
     */
    public function unbound_session_past_grace_is_invalidated()
    {
        Log::spy();

        config(['tenancy.session.unbound-grace-seconds' => 3600]);

        $request = $this->requestWithSession([
            self::LOGIN_KEY => 1,
            EnsureSessionBelongsToTenant::FIRST_SEEN_KEY => time() - 3601,
        ]);

        $this->runMiddleware($request);

        $this->assertFalse($request->session()->exists(self::LOGIN_KEY));

        Log::shouldHaveReceived('warning')->once()->withArgs(function ($message, $context) {
            return $message === 'tenancy.session_tenant_mismatch' && $context['reason'] === 'unbound';
        });
    }

    /**
     * @test
     */
    public function grace_does_not_cover_session_bound_to_another_website()
    {
        config(['tenancy.session.unbound-grace-seconds' => 3600]);

        $request = $this->requestWithSession([
            self::LOGIN_KEY => 1,
            EnsureSessionBelongsToTenant::SESSION_KEY => (string) ($this->website->getKey() + 1000),
        ]);

        $this->runMiddleware($request);

        $this->assertFalse($request->session()->exists(self::LOGIN_KEY));
    }

    /**
     * @test
     */
    public function guest_session_is_left_alone()
    {
        Log::spy();

        $request = $this->requestWithSession([
            'cart' => 'kept',
        ]);

        $this->runMiddleware($request);

        $this->assertSame('kept', $request->session()->get('cart'));

        Log::shouldNotHaveReceived('warning');
    }

    /**
     * @test
     */
    public function request_without_session_passes()
    {
        $this->assertSame(static::RESPONSE, $this->runMiddleware(Request::create('http://local.testing/')));
    }

    protected function requestWithSession(array $data): Request
    {
        /** @var Session $session */
        $session = $this->app['session']->driver('array');

        $session->start();

        foreach ($data as $key => $value) {
            $session->put($key, $value);
        }

        $request = Request::create('http://local.testing/');

        $request->setLaravelSession($session);

        return $request;
    }

    protected function runMiddleware(Request $request)
    {
        return (new EnsureSessionBelongsToTenant())->handle($request, function () {
            return static::RESPONSE;
        });
    }
}
