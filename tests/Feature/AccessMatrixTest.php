<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureConsoleAuthenticated;
use App\Http\Middleware\EnsureMasterAdmin;
use App\Http\Middleware\RequireConsoleRole;
use App\Models\CreditTransaction;
use App\Models\Reseller;
use App\Models\Subscriber;
use App\Models\User;
use App\Support\ConsoleActor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Rebuild design §8/§10: every console API route is called as an anonymous visitor and as a reseller.
 * A route under api/ that is neither public (listed below) nor protected by a console middleware fails the test,
 * so a new route cannot ship without a role decision.
 */
class AccessMatrixTest extends TestCase
{
    use RefreshDatabase;

    private const PUBLIC = ['api/session', 'api/login', 'api/logout', 'api/v1/two-factor/challenge'];

    /** @return array<int, array{method: string, uri: string, roles: string[]}> */
    private function consoleRoutes(): array
    {
        $out = [];
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            if (! str_starts_with($uri, 'api/')) {
                continue;
            }
            $method = collect($route->methods())->first(fn ($m) => $m !== 'HEAD');
            $mw = $route->gatherMiddleware();
            $roles = null;
            foreach ($mw as $m) {
                if (is_string($m) && str_starts_with($m, RequireConsoleRole::class.':')) {
                    $roles = explode(',', substr($m, strlen(RequireConsoleRole::class) + 1));
                }
            }
            $roles ??= in_array(EnsureMasterAdmin::class, $mw, true) ? ['master']
                : (in_array(EnsureConsoleAuthenticated::class, $mw, true) ? ['master', 'reseller'] : null);
            if ($roles === null) {
                $this->assertContains($uri, self::PUBLIC, "api route {$method} {$uri} has no console role middleware and is not listed as public");

                continue;
            }
            $out[] = ['method' => $method, 'uri' => preg_replace('/\{[^}]+\}/', '999999', $uri), 'roles' => $roles];
        }
        $this->assertGreaterThan(40, count($out), 'route discovery found too few console routes');

        return $out;
    }

    public function test_every_console_route_rejects_anonymous_callers(): void
    {
        foreach ($this->consoleRoutes() as $r) {
            $status = $this->json($r['method'], '/'.$r['uri'])->status();
            $this->assertSame(401, $status, "anonymous {$r['method']} /{$r['uri']}");
        }
    }

    public function test_resellers_are_refused_master_only_routes_and_reach_their_own(): void
    {
        $reseller = Reseller::create(['name' => 'R1', 'email' => 'r1@example.test', 'password' => bcrypt('x')]);
        foreach ($this->consoleRoutes() as $r) {
            $this->flushSession();
            $status = $this->withSession(['reseller_id' => $reseller->id])->json($r['method'], '/'.$r['uri'])->status();
            if (in_array('reseller', $r['roles'], true)) {
                $this->assertNotContains($status, [401, 403], "reseller should reach {$r['method']} /{$r['uri']}");
                $this->assertLessThan(500, $status, "reseller {$r['method']} /{$r['uri']} crashed");
            } else {
                $this->assertSame(403, $status, "reseller must be refused {$r['method']} /{$r['uri']}");
            }
        }
    }

    public function test_v1_me_reports_the_role(): void
    {
        $this->getJson('/api/v1/me')->assertStatus(401);
        $this->withSession(['reseller_id' => 5])->getJson('/api/v1/me')->assertOk()->assertJson(['role' => 'reseller', 'id' => 5]);
        $this->flushSession();
        $admin = User::factory()->create();
        $this->actingAs($admin)->getJson('/api/v1/me')->assertOk()->assertJson(['role' => 'master', 'id' => $admin->id]);
    }

    public function test_master_can_show_a_subscriber_without_its_password(): void
    {
        $sub = Subscriber::create(['name' => 's', 'username' => 'show1', 'password' => bcrypt('x'), 'raw_password' => 'plainpw1']);
        $res = $this->actingAs(User::factory()->create())->getJson("/api/users/{$sub->id}")->assertOk();
        $this->assertSame('show1', $res->json('item.username'));
        $this->assertStringNotContainsString('plainpw1', $res->getContent());
        $this->assertArrayNotHasKey('password', $res->json('item'));
    }

    public function test_reseller_scope_limits_queries_to_own_rows(): void
    {
        $a = Reseller::create(['name' => 'A', 'email' => 'a@example.test']);
        $b = Reseller::create(['name' => 'B', 'email' => 'b@example.test']);
        Subscriber::create(['name' => 'a1', 'username' => 'a1', 'reseller_id' => $a->id]);
        Subscriber::create(['name' => 'b1', 'username' => 'b1', 'reseller_id' => $b->id]);
        CreditTransaction::create(['reseller_id' => $b->id, 'amount' => 5, 'direction' => 'issued']);

        $this->assertSame(['a1'], Subscriber::visibleTo(ConsoleActor::reseller($a->id))->pluck('username')->all());
        $this->assertSame(0, CreditTransaction::visibleTo(ConsoleActor::reseller($a->id))->count());
        $this->assertSame(2, Subscriber::visibleTo(ConsoleActor::master(1))->count());
        $this->assertSame(0, Subscriber::visibleTo(ConsoleActor::fromRequest(request()))->count());
    }

    public function test_reseller_cannot_read_change_or_delete_another_resellers_subscriber_on_the_current_api(): void
    {
        $a = Reseller::create(['name' => 'A', 'email' => 'a@example.test', 'capacity' => 10, 'credits' => 10]);
        $b = Reseller::create(['name' => 'B', 'email' => 'b@example.test']);
        $other = Subscriber::create(['name' => 'b1', 'username' => 'b1', 'reseller_id' => $b->id, 'status' => 'active']);

        $list = $this->withSession(['reseller_id' => $a->id])->getJson('/api/users')->json();
        $this->assertStringNotContainsString('"b1"', json_encode($list));
        foreach ([['GET', []], ['PUT', ['status' => 'paused']], ['DELETE', []], ['POST', []]] as [$method, $body]) {
            $uri = $method === 'POST' ? "/api/users/{$other->id}/renew" : "/api/users/{$other->id}";
            $this->flushSession();
            $status = $this->withSession(['reseller_id' => $a->id])->json($method, $uri, $body)->status();
            $this->assertContains($status, [403, 404], "{$method} {$uri} answered {$status}");
        }
        $this->assertSame('active', $other->fresh()?->status, 'the other reseller\'s subscriber must be unchanged');
    }
}
