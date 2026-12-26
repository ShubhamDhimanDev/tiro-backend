<?php

use App\Enums\OrderStatus;
use App\Enums\PaymentType;
use App\Mcp\Servers\AdminServer;
use App\Mcp\Tools\ChangeAdminTool;
use App\Mcp\Tools\DescribeAdminActionTool;
use App\Mcp\Tools\ListAdminActionsTool;
use App\Mcp\Tools\ReadAdminTool;
use App\Mcp\Tools\RunSensitiveAdminActionTool;
use App\Mcp\Tools\UploadToAdminTool;
use App\Models\AuditLog;
use App\Models\Faq;
use App\Models\Media;
use App\Models\Order;
use App\Models\Payment;
use App\Models\TyreModel;
use App\Models\TyreVariant;
use App\Models\User;
use App\Services\Mcp\AdminActionCatalogue;
use App\Services\Mcp\AdminActionDescriber;
use App\Services\Payments\StripePaymentGateway;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Mcp\Server\Testing\PendingTestResponse;
use Tests\Support\FakeStripePaymentGateway;

/**
 * The Claude connector must do exactly what the panel does for the same staff
 * member: same permissions, same validation, same side effects.
 */
beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    usePassportTestKeys();
});

function claudeAs(string $role): PendingTestResponse
{
    $user = User::factory()->create();
    $user->assignRole($role);

    return AdminServer::actingAs($user, 'api');
}

/**
 * @return array<string, mixed>
 */
function variantFields(TyreVariant $variant, array $overrides = []): array
{
    return [
        ...$variant->only(['sku', 'slug', 'width', 'profile', 'rim_diameter', 'load_index', 'speed_rating', 'base_price']),
        'sidewall' => $variant->sidewall->value,
        'status' => $variant->status->value,
        ...$overrides,
    ];
}

it('lists only the actions the staff role allows', function () {
    claudeAs('ecommerce')->tool(ListAdminActionsTool::class)
        ->assertOk()
        ->assertSee(['products.variants.update', 'orders.index'])
        ->assertDontSee(['orders.refund', 'users.store', 'audit-log.index']);
});

it('can read every screen in the panel as a super admin', function () {
    $admin = User::factory()->create();
    $admin->assignRole('super_admin');
    $catalogue = app(AdminActionCatalogue::class);

    $screens = array_filter(
        $catalogue->forUser($admin),
        fn ($route, $name) => in_array('GET', $route->methods(), true) && $route->parameterNames() === [],
        ARRAY_FILTER_USE_BOTH,
    );

    expect(count($screens))->toBeGreaterThan(20);

    foreach (array_keys($screens) as $action) {
        AdminServer::actingAs($admin, 'api')->tool(ReadAdminTool::class, ['action' => $action])->assertOk();
    }
});

it('describes the fields of every write action', function () {
    $catalogue = app(AdminActionCatalogue::class);
    $admin = User::factory()->create();
    $admin->assignRole('super_admin');

    foreach ($catalogue->forUser($admin) as $action => $route) {
        if (Str::endsWith($action, ['.store', '.update']) && $action !== 'inventory.locations.zones.store' && $action !== 'locations.zones.suburbs.store') {
            expect(app(AdminActionDescriber::class)->fields($route))->not->toBeEmpty("{$action} has no described fields");
        }
    }
});

it('spells out allowed values when describing an action', function () {
    claudeAs('super_admin')->tool(DescribeAdminActionTool::class, ['action' => 'content.pages.store'])
        ->assertOk()
        ->assertSee(['one of: ', 'published', 'sort_order', 'change-admin']);
});

it('includes data a screen loads late', function () {
    claudeAs('super_admin')->tool(ReadAdminTool::class, ['action' => 'dispatch.index'])
        ->assertOk()
        ->assertSee(['"shifts":', '"bookings":']);
});

it('passes filters through to the screen', function () {
    $wanted = Order::factory()->confirmed()->create();
    $other = Order::factory()->confirmed()->create();

    claudeAs('operations')->tool(ReadAdminTool::class, [
        'action' => 'orders.index',
        'query' => ['search' => $wanted->order_number],
    ])->assertOk()->assertSee($wanted->order_number)->assertDontSee($other->order_number);
});

it('outlines an oversized answer and serves it in parts', function () {
    $model = TyreModel::factory()->create();
    foreach (range(1, 200) as $width) {
        TyreVariant::factory()->create(['tyre_model_id' => $model->id, 'width' => 100 + $width]);
    }
    $read = ['action' => 'products.models.variants.index', 'params' => ['tyreModel' => $model->id]];

    claudeAs('ecommerce')->tool(ReadAdminTool::class, $read)
        ->assertOk()->assertSee(['"too_large":true', '"tyreVariants":{"items":200']);

    claudeAs('ecommerce')->tool(ReadAdminTool::class, [...$read, 'pick' => 'tyreVariants', 'offset' => 199, 'limit' => 5])
        ->assertOk()->assertSee(['"total":200', '"width":300'])->assertDontSee('"width":299');
});

it('updates a price and records who and what in the audit log', function () {
    $variant = TyreVariant::factory()->create(['base_price' => 10000]);

    claudeAs('ecommerce')->tool(ChangeAdminTool::class, [
        'action' => 'products.variants.update',
        'params' => ['tyreVariant' => $variant->id],
        'data' => variantFields($variant, ['base_price' => 12900]),
    ])->assertOk()->assertSee('Variant updated.');

    expect($variant->fresh()->base_price)->toBe(12900);

    $log = AuditLog::query()->where('action', 'claude.products.variants.update')->sole();
    expect($log->actor_id)->toBe($log->auditable_id)
        ->and($log->after['data']['base_price'])->toBe(12900);
});

it('returns the panel validation errors and saves nothing', function () {
    $variant = TyreVariant::factory()->create(['base_price' => 10000]);

    claudeAs('ecommerce')->tool(ChangeAdminTool::class, [
        'action' => 'products.variants.update',
        'params' => ['tyreVariant' => $variant->id],
        'data' => variantFields($variant, ['base_price' => -5]),
    ])->assertHasErrors()->assertSee('base_price');

    expect($variant->fresh()->base_price)->toBe(10000)
        ->and(AuditLog::query()->where('action', 'like', 'claude.%')->exists())->toBeFalse();
});

it('refuses a write the staff role does not allow', function () {
    $faq = Faq::factory()->create();

    claudeAs('operations')->tool(RunSensitiveAdminActionTool::class, [
        'action' => 'content.faqs.destroy',
        'params' => ['faq' => $faq->id],
        'reason' => 'Clean-up',
    ])->assertHasErrors(['Your staff role does not allow this action.']);

    expect($faq->fresh())->not->toBeNull();
});

it('will not run a sensitive action through the ordinary write tool', function () {
    $faq = Faq::factory()->create();

    claudeAs('super_admin')->tool(ChangeAdminTool::class, [
        'action' => 'content.faqs.destroy',
        'params' => ['faq' => $faq->id],
    ])->assertHasErrors()->assertSee('run-sensitive-admin-action');

    expect($faq->fresh())->not->toBeNull();
});

it('treats everything except plain creates and updates as sensitive', function () {
    $catalogue = app(AdminActionCatalogue::class);
    $admin = User::factory()->create();
    $admin->assignRole('super_admin');

    $sensitive = array_keys(array_filter(
        $catalogue->forUser($admin),
        fn ($route, $name) => $catalogue->kind($name, $route)->value === 'sensitive',
        ARRAY_FILTER_USE_BOTH,
    ));

    expect($sensitive)->toContain(
        'orders.refund', 'orders.cancel', 'orders.status.update', 'dispatch.bookings.move', 'dispatch.bookings.cancel',
        'users.store', 'bookings.technicians.login.store', 'price-guarantee-claims.approve', 'media.destroy',
    );
});

it('reports a refusal the panel shows as an error message', function () {
    $order = Order::factory()->create(['status' => OrderStatus::Completed]);

    claudeAs('operations')->tool(RunSensitiveAdminActionTool::class, [
        'action' => 'orders.cancel',
        'params' => ['order' => $order->id],
        'reason' => 'Customer asked',
    ])->assertHasErrors(['This order can no longer be cancelled.']);
});

it('refunds once per idempotency key and demands one', function () {
    $this->app->instance(StripePaymentGateway::class, new FakeStripePaymentGateway);
    $order = Order::factory()->confirmed()->create(['grand_total' => 75600]);
    Payment::factory()->succeeded()->create(['order_id' => $order->id, 'type' => PaymentType::Charge, 'amount' => 75600]);

    $refund = [
        'action' => 'orders.refund',
        'params' => ['order' => $order->id],
        'data' => ['amount' => 1000, 'reason' => 'Goodwill'],
        'reason' => 'Goodwill',
    ];

    claudeAs('operations')->tool(RunSensitiveAdminActionTool::class, $refund)
        ->assertHasErrors()->assertSee('idempotency_key');

    $refund['idempotency_key'] = (string) Str::uuid();
    claudeAs('operations')->tool(RunSensitiveAdminActionTool::class, $refund)->assertOk();
    claudeAs('operations')->tool(RunSensitiveAdminActionTool::class, $refund)->assertOk();

    expect(Payment::query()->where('type', PaymentType::Refund)->count())->toBe(1);
});

it('explains a missing record and a missing parameter', function () {
    claudeAs('operations')->tool(ReadAdminTool::class, ['action' => 'orders.show', 'params' => ['order' => 999999]])
        ->assertHasErrors(['No record exists with that id.']);

    claudeAs('operations')->tool(ReadAdminTool::class, ['action' => 'orders.show'])
        ->assertHasErrors()->assertSee('order');
});

it('refuses staff whose email is not verified', function () {
    $user = User::factory()->unverified()->create();
    $user->assignRole('super_admin');

    AdminServer::actingAs($user, 'api')->tool(ReadAdminTool::class, ['action' => 'users.index'])->assertHasErrors();
});

it('uploads an image to the media library', function () {
    Queue::fake();
    Storage::fake(Media::INCOMING_DISK);
    $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    claudeAs('ecommerce')->tool(UploadToAdminTool::class, [
        'action' => 'media.store',
        'files' => [['name' => 'hero.png', 'base64' => $png]],
    ])->assertOk()->assertSee('hero.png');

    expect(Media::query()->where('original_name', 'hero.png')->exists())->toBeTrue();
});

it('dry-runs a product import without saving products', function () {
    claudeAs('ecommerce')->tool(UploadToAdminTool::class, [
        'action' => 'products.import.store',
        'data' => ['dry_run' => true],
        'files' => [['name' => 'products.json', 'text' => '[]']],
    ])->assertOk()->assertSee('"dryRun":true');
});

it('puts the outer request and guard back after a call', function () {
    $before = app('request');

    claudeAs('super_admin')->tool(ReadAdminTool::class, ['action' => 'dashboard'])->assertOk();

    expect(app(Request::class))->toBe($before);
});
