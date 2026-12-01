<?php

use App\Http\Controllers\Auth\LoginController;
use App\Http\Middleware\EnsureAccountIsActive;
use App\Http\Middleware\RedirectIfAuthenticated;
use App\User;
use Illuminate\Auth\AuthManager;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Cookie\CookieJar;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Events\Dispatcher;
use Illuminate\Hashing\BcryptHasher;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\ResponseFactory;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Session\NullSessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use PHPUnit\Framework\TestCase;

/** Real authentication and session services, with isolated SQLite account fixtures only. */
class InactiveLoginTest extends TestCase
{
    private $app;
    private $db;
    private $session;
    private $cookies;

    protected function setUp()
    {
        $this->app = new Container;
        Container::setInstance($this->app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);
        $this->app->instance('config', new Repository([
            'app' => ['key' => 'synthetic-test-key'],
            'database' => ['default' => 'default'],
            'auth' => [
                'defaults' => ['guard' => 'web'],
                'guards' => ['web' => ['driver' => 'session', 'provider' => 'users']],
                'providers' => ['users' => ['driver' => 'eloquent', 'model' => User::class]],
            ],
        ]));
        $this->db = new Capsule($this->app);
        foreach (['default', 'dms'] as $connection) {
            $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''], $connection);
        }
        $this->db->getDatabaseManager()->setDefaultConnection('default');
        $this->db->setAsGlobal();
        $this->db->bootEloquent();
        $this->app->instance('db', $this->db->getDatabaseManager());
        $this->schema();

        $this->session = new Store('inactive_login_test', new NullSessionHandler);
        $this->session->start();
        $this->app->instance('session.store', $this->session);
        $this->app->instance('session', $this->session);
        $this->cookies = new CookieJar;
        $this->app->instance('cookie', $this->cookies);
        $this->app->instance('events', new Dispatcher($this->app));
        $this->app->instance('hash', new BcryptHasher(['rounds' => 4]));
        $this->app->instance('validator', new Factory(new Translator(new ArrayLoader, 'en'), $this->app));

        $routes = new RouteCollection;
        $routes->add((new Route('GET', 'login', function () {}))->name('login'));
        $url = new UrlGenerator($routes, Request::create('https://portal.example.test/login'));
        $redirector = new Redirector($url);
        $redirector->setSession($this->session);
        $this->app->instance('url', $url);
        $this->app->instance('redirect', $redirector);
        $this->app->instance(Illuminate\Contracts\Routing\ResponseFactory::class, new ResponseFactory(
            $this->createMock(Illuminate\Contracts\View\Factory::class), $redirector
        ));
        $this->app->instance('auth', new AuthManager($this->app));
    }

    protected function tearDown()
    {
        foreach (['default', 'dms'] as $connection) $this->db->getDatabaseManager()->disconnect($connection);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication(null);
        Container::setInstance(null);
    }

    private function schema()
    {
        $schema = $this->db->connection()->getSchemaBuilder();
        $schema->create('users', function ($table) {
            $table->increments('id');
            $table->string('name');
            $table->string('email');
            $table->string('password');
            $table->string('role');
            $table->string('status')->nullable();
            $table->string('remember_token')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
        foreach (['dealers', 'mega_dealers', 'center_chiefs', 'clients'] as $name) {
            $schema->create($name, function ($table) {
                $table->increments('id');
                $table->integer('user_id');
                $table->string('status')->nullable();
                $table->softDeletes();
            });
        }
        $this->db->connection('dms')->getSchemaBuilder()->create('area_distributors', function ($table) {
            $table->increments('id');
            $table->integer('user_id');
            $table->string('status')->nullable();
            $table->softDeletes();
        });
    }

    private function account($role = 'Dealer', array $attributes = [], $profileTable = null, array $profile = [])
    {
        $id = $this->db->table('users')->insertGetId(array_replace([
            'name' => 'Fixture Account', 'email' => 'fixture@example.invalid',
            'password' => $this->app['hash']->make('synthetic-password'),
            'role' => $role, 'status' => 'Active', 'remember_token' => 'synthetic-remember-token',
        ], $attributes));
        if ($profileTable) {
            $this->db->table($profileTable)->insert(array_replace(['user_id' => $id, 'status' => 'Active'], $profile));
        }
        return User::findOrFail($id);
    }

    private function request($parameters = [], $json = true, $path = '/login', $method = 'POST')
    {
        $request = InactiveLoginRequest::create('https://portal.example.test' . $path, $method, $parameters);
        if ($json) $request->headers->set('Accept', 'application/json');
        $request->setLaravelSession($this->session);
        $request->setUserResolver(function ($guard = null) { return Auth::guard($guard)->user(); });
        $this->app->instance('request', $request);
        $this->app['url']->setRequest($request);
        return $request;
    }

    private function login(User $user, array $overrides = [], $json = true)
    {
        $request = $this->request(array_replace([
            'email' => $user->email, 'password' => 'synthetic-password', 'selected_role' => $user->role,
        ], $overrides), $json);
        if (!$json) $request->headers->set('referer', 'https://portal.example.test/login');
        return (new LoginController)->login($request);
    }

    private function assertInactiveResponse($response, User $user)
    {
        $this->assertSame(403, $response->getStatusCode());
        $data = $response->getData(true);
        $this->assertFalse($data['success']);
        $this->assertSame('account_inactive', $data['code']);
        $this->assertEquals($user->id, $data['user_id']);
        $this->assertArrayHasKey('offline_login', $data);
        $this->assertNull($data['offline_login']);
        $this->assertSame($this->session->token(), $data['csrf_token']);
        $this->assertStringContainsString('inactive', strtolower($data['message']));
        $this->assertTrue(Auth::guest());
        $this->assertFalse($this->session->has(Auth::guard()->getName()));
    }

    public function allRoles()
    {
        return [['Admin'], ['Dealer'], ['Mega Dealer'], ['center_chief'], ['Client'], ['Customer'], ['Area Distributor']];
    }

    /** @dataProvider allRoles */
    public function test_inactive_primary_user_cannot_login_for_any_role($role)
    {
        $user = $this->account($role, ['status' => '  iNaCtIvE  ']);
        $oldToken = $this->session->token();
        $oldSession = $this->session->getId();
        $this->session->put('private_session_value', 'must-be-cleared');

        $this->assertInactiveResponse($this->login($user), $user);
        $this->assertFalse($this->session->has('private_session_value'));
        $this->assertNotSame($oldSession, $this->session->getId());
        $this->assertNotSame($oldToken, $this->session->token());
        $this->assertNotEmpty($this->session->token());
    }

    public function profileRoles()
    {
        return [
            ['Dealer', 'dealers'], ['mega_dealer', 'mega_dealers'],
            ['Center Chief', 'center_chiefs'], ['Client', 'clients'], ['Customer', 'clients'],
        ];
    }

    /** @dataProvider profileRoles */
    public function test_inactive_owned_profile_cannot_login_even_when_user_is_active($role, $table)
    {
        $user = $this->account($role, [], $table, ['status' => ' Inactive ']);
        $this->assertInactiveResponse($this->login($user), $user);
    }

    /** @dataProvider profileRoles */
    public function test_deleted_owned_profile_cannot_login($role, $table)
    {
        $user = $this->account($role, [], $table, ['deleted_at' => '2026-01-01 00:00:00']);
        $this->assertInactiveResponse($this->login($user), $user);
    }

    /** @dataProvider profileRoles */
    public function test_legacy_null_status_user_and_profile_can_login($role, $table)
    {
        $user = $this->account($role, ['status' => null], $table, ['status' => null]);
        $response = $this->login($user);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertTrue($response->getData(true)['success']);
        $this->assertEquals($user->id, Auth::id());
        $this->assertNotNull($response->getData(true)['offline_login']);
    }

    public function test_legacy_missing_profile_can_login_and_mega_dealer_can_use_dealer_button()
    {
        $user = $this->account('Mega Dealer', ['status' => null]);
        $response = $this->login($user, ['selected_role' => 'dealer']);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertEquals($user->id, Auth::id());
    }

    public function test_mega_dealer_uses_owned_primary_profile_even_if_legacy_dealer_or_dms_ad_is_inactive()
    {
        $user = $this->account('Mega Dealer', [], 'mega_dealers');
        $this->db->table('dealers')->insert(['user_id' => $user->id, 'status' => 'Inactive']);
        $this->db->connection('dms')->table('area_distributors')->insert(['user_id' => $user->id, 'status' => 'Inactive']);
        $this->assertSame(200, $this->login($user, ['selected_role' => 'dealer'])->getStatusCode());
        $this->assertEquals($user->id, Auth::id());
    }

    public function test_center_chief_uses_owned_profile_instead_of_legacy_dealer_status()
    {
        $user = $this->account('center_chief', [], 'center_chiefs');
        $this->db->table('dealers')->insert(['user_id' => $user->id, 'status' => 'Inactive']);
        $this->assertSame(200, $this->login($user)->getStatusCode());
        $this->assertEquals($user->id, Auth::id());
    }

    public function distributorProfileStates()
    {
        return [[null], [['status' => ' Inactive ']], [['status' => 'Active', 'deleted_at' => '2026-01-01 00:00:00']]];
    }

    /** @dataProvider distributorProfileStates */
    public function test_existing_area_distributor_profile_requirement_remains_enforced($profile)
    {
        $user = $this->account('Area Distributor');
        if ($profile !== null) $this->db->connection('dms')->table('area_distributors')->insert(array_replace(['user_id' => $user->id], $profile));
        $this->assertInactiveResponse($this->login($user), $user);
    }

    public function test_area_distributor_with_active_dms_profile_can_login()
    {
        $user = $this->account('Area Distributor');
        $this->db->connection('dms')->table('area_distributors')->insert(['user_id' => $user->id, 'status' => 'Active']);
        $response = $this->login($user);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('/ad-dashboard', $response->getData(true)['redirect']);
        $this->assertEquals($user->id, Auth::id());
    }

    public function test_deleted_primary_user_and_inactive_role_marker_cannot_login()
    {
        $user = $this->account('Dealer', ['deleted_at' => '2026-01-01 00:00:00']);
        $this->assertInactiveResponse($this->login($user), $user);
        $this->db->table('users')->where('id', $user->id)->update(['deleted_at' => null, 'role' => 'Inactive Dealer']);
        $this->assertInactiveResponse($this->login($user->fresh(), ['selected_role' => 'dealer']), $user);
    }

    public function test_inactive_account_is_rejected_before_role_selection_check()
    {
        $user = $this->account('Dealer', ['status' => 'Inactive']);
        $this->assertInactiveResponse($this->login($user, ['selected_role' => 'client']), $user);
    }

    public function test_wrong_password_does_not_disclose_inactive_account_or_revoke_cached_identity()
    {
        $user = $this->account('Dealer', ['status' => 'Inactive']);
        $response = $this->login($user, ['password' => 'incorrect-password']);
        $this->assertSame(422, $response->getStatusCode());
        $data = $response->getData(true);
        $this->assertSame('Invalid credentials.', $data['message']);
        $this->assertArrayNotHasKey('user_id', $data);
        $this->assertArrayNotHasKey('offline_login', $data);
        $this->assertArrayNotHasKey('code', $data);
        $this->assertTrue(Auth::guest());
    }

    public function test_existing_session_is_rejected_before_guest_redirect_and_protected_handler()
    {
        $user = $this->account('Dealer', [], 'dealers', ['status' => 'Inactive']);
        $request = $this->request([], true, '/login', 'GET');
        $this->session->put(Auth::guard()->getName(), $user->id);
        $protectedHandlerRan = false;
        $response = (new EnsureAccountIsActive)->handle($request, function ($request) use (&$protectedHandlerRan) {
            $protectedHandlerRan = true;
            return (new RedirectIfAuthenticated)->handle($request, function () { return new Response('guest'); });
        });
        $this->assertFalse($protectedHandlerRan);
        $this->assertInactiveResponse($response, $user);
    }

    public function test_remember_cookie_cannot_restore_inactive_account()
    {
        $user = $this->account('Client', [], 'clients', ['status' => 'Inactive']);
        $request = $this->request([], true, '/api/offline/session', 'GET');
        $guard = Auth::guard();
        $request->cookies->set($guard->getRecallerName(), $user->id . '|synthetic-remember-token|' . $user->password);
        $response = (new EnsureAccountIsActive)->handle($request, function () {
            $this->fail('Inactive remembered identity reached protected handler.');
        });
        $this->assertInactiveResponse($response, $user);
        $this->assertNotSame('synthetic-remember-token', $user->fresh()->remember_token);
        $forgotten = array_values(array_filter($this->cookies->getQueuedCookies(), function ($cookie) use ($guard) {
            return $cookie->getName() === $guard->getRecallerName() && $cookie->getExpiresTime() < time();
        }));
        $this->assertCount(1, $forgotten);
    }

    public function test_inactive_html_session_redirects_to_login_with_visible_reason()
    {
        $user = $this->account('Admin', ['status' => 'Inactive']);
        $request = $this->request([], false, '/dashboard', 'GET');
        $this->session->put(Auth::guard()->getName(), $user->id);
        $response = (new EnsureAccountIsActive)->handle($request, function () {
            $this->fail('Inactive identity reached protected HTML page.');
        });
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('https://portal.example.test/login', $response->getTargetUrl());
        $this->assertStringContainsString('inactive', strtolower(implode(' ', $this->session->get('errors')->all())));
        $this->assertEquals($user->id, $this->session->get('inactive_user_id'));
        $this->assertContains('inactive_user_id', $this->session->get('_flash.new'));
        $this->assertTrue(Auth::guest());
    }

    public function test_inactive_html_login_flashes_account_identity_and_real_inactive_reason()
    {
        $user = $this->account('Dealer', [], 'dealers', ['status' => 'Inactive']);
        $response = $this->login($user, [], false);
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('https://portal.example.test/login', $response->getTargetUrl());
        $this->assertSame('Your account is inactive. Contact your administrator.', $this->session->get('errors')->first('email'));
        $this->assertEquals($user->id, $this->session->get('inactive_user_id'));
        $this->assertContains('inactive_user_id', $this->session->get('_flash.new'));
        $this->assertTrue(Auth::guest());
    }

    public function test_wrong_password_html_login_never_flashes_inactive_account_identity()
    {
        $user = $this->account('Dealer', ['status' => 'Inactive']);
        $response = $this->login($user, ['password' => 'incorrect-password'], false);
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('Invalid credentials.', $this->session->get('errors')->first('email'));
        $this->assertFalse($this->session->has('inactive_user_id'));
        $this->assertTrue(Auth::guest());
    }

    public function test_active_session_and_guest_can_continue_normally()
    {
        $request = $this->request([], true, '/api/offline/session', 'GET');
        $expected = new Response('allowed');
        $this->assertSame($expected, (new EnsureAccountIsActive)->handle($request, function () use ($expected) { return $expected; }));
        $user = $this->account('Dealer', ['status' => null]);
        Auth::guard()->login($user);
        $this->assertSame($expected, (new EnsureAccountIsActive)->handle($request, function () use ($expected) { return $expected; }));
        $this->assertEquals($user->id, Auth::id());
    }

    /** Actual production Kernel registers the web group, aliases and middleware priority. */
    private function routePipeline(Request $request, array $routeMiddleware)
    {
        $foundation = $this->createMock(Illuminate\Foundation\Application::class);
        $foundation->method('runningInConsole')->willReturn(false);
        $this->app->instance(Illuminate\Foundation\Application::class, $foundation);
        $this->app->instance(Illuminate\Contracts\Foundation\Application::class, $foundation);
        $this->app->instance(Illuminate\Contracts\Cookie\QueueingFactory::class, $this->cookies);
        $this->app->instance(Illuminate\Contracts\View\Factory::class, $this->createMock(Illuminate\Contracts\View\Factory::class));
        $encrypter = new Illuminate\Encryption\Encrypter(str_repeat('x', 32), 'AES-256-CBC');
        $this->app->instance(Illuminate\Contracts\Encryption\Encrypter::class, $encrypter);
        $this->app['config']->set('session', [
            'driver' => 'isolated', 'lottery' => [0, 100], 'lifetime' => 120,
            'expire_on_close' => false, 'path' => '/', 'domain' => null,
        ]);
        $manager = $this->getMockBuilder(Illuminate\Session\SessionManager::class)
            ->disableOriginalConstructor()->setMethods(['driver', 'getSessionConfig'])->getMock();
        $manager->method('driver')->willReturn($this->session);
        $manager->method('getSessionConfig')->willReturn($this->app['config']->get('session'));
        $this->app->instance(Illuminate\Session\SessionManager::class, $manager);

        $router = new Illuminate\Routing\Router($this->app['events'], $this->app);
        $this->app->instance(Illuminate\Contracts\Routing\Registrar::class, $router);
        new App\Http\Kernel($foundation, $router);
        $router->match([$request->method()], $request->path(), function () {
            return new Response('protected handler');
        })->middleware(array_merge(['web'], $routeMiddleware));
        $request->cookies->set($this->session->getName(), $encrypter->encrypt($this->session->getId(), false));
        return $router->dispatch($request);
    }

    public function protectedRequests()
    {
        return [
            ['GET', '/login', ['guest']], ['POST', '/login', ['guest']],
            ['GET', '/restricted-action', ['auth']], ['POST', '/restricted-action', ['auth']],
        ];
    }

    /** @dataProvider protectedRequests */
    public function test_registered_web_pipeline_revokes_inactive_session_before_guest_auth_or_csrf($method, $path, $middleware)
    {
        $user = $this->account('Dealer', [], 'dealers', ['status' => 'Inactive']);
        $request = $this->request([], true, $path, $method);
        $this->session->put(Auth::guard()->getName(), $user->id);
        $oldToken = $this->session->token();
        // POST deliberately has no CSRF token: inactivity must be handled first.
        $this->assertInactiveResponse($this->routePipeline($request, $middleware), $user);
        $this->assertNotSame($oldToken, $this->session->token());
    }

    public function test_registered_web_pipeline_still_enforces_csrf_for_active_accounts()
    {
        $user = $this->account('Admin');
        $request = $this->request([], true, '/restricted-action', 'POST');
        $this->session->put(Auth::guard()->getName(), $user->id);
        $this->expectException(Illuminate\Session\TokenMismatchException::class);
        $this->routePipeline($request, ['auth']);
    }
}

class InactiveLoginRequest extends Request
{
    public function validate(array $rules)
    {
        return Container::getInstance()->make('validator')->make($this->all(), $rules)->validate();
    }
}
