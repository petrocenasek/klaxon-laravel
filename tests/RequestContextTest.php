<?php

namespace Klaxon\Laravel\Tests;

use Illuminate\Auth\GenericUser;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Klaxon\Laravel\Tests\Concerns\InspectsOutbox;
use RuntimeException;

/**
 * Request context (spec 7.2, acceptance criterion 7): method, URL, route, Referer, selected headers, field names,
 * user ID; for Livewire/Filament the component and the called method from the payload and Referer as the real page.
 */
class RequestContextTest extends TestCase
{
    use InspectsOutbox;

    public function test_under_octane_the_request_and_user_come_from_the_current_request_container(): void
    {
        // Octane handles every request in a clone of the application and switches Container::getInstance() to it.
        $route = Route::post('/zakazky/{id}', fn () => null)->name('zakazky.update');
        $request = Request::create('https://admin.example.cz/zakazky/7?tab=platby', 'POST');
        $request->setRouteResolver(fn () => $route->bind($request));
        $sandbox = clone $this->app;
        $sandbox->instance('request', $request);
        $sandbox->make('auth')->guard()->setUser(new GenericUser(['id' => 42]));
        Container::setInstance($sandbox);

        try {
            report(new RuntimeException('Chyba v požadavku pod Octane'));
        } finally {
            Container::setInstance($this->app);
        }

        $event = $this->onlyEvent();
        $this->assertSame('https://admin.example.cz/zakazky/7?tab=platby', $event['request']['url']);
        $this->assertSame('zakazky.update', $event['request']['route']);
        $this->assertSame(['id' => '42'], $event['user']);
    }

    public function test_an_http_error_carries_the_request_and_the_user_id(): void
    {
        Route::post('/orders', fn () => throw new RuntimeException('Uložení zakázky selhalo'))->name('orders.store');

        $this->actingAs(new GenericUser(['id' => 3, 'name' => 'Petr Novák', 'email' => 'petr@example.com']))
            ->withHeaders(['Referer' => 'https://vnt.example.cz/orders/create', 'User-Agent' => 'Mozilla/5.0'])
            ->post('/orders?tab=detail', ['note' => 'Doprava zdarma', 'items' => [1, 2]])
            ->assertStatus(500);

        $event = $this->onlyEvent();
        $this->assertSame('POST', $event['request']['method']);
        $this->assertSame('http://localhost/orders?tab=detail', $event['request']['url']);
        $this->assertSame('orders.store', $event['request']['route']);
        $this->assertSame('https://vnt.example.cz/orders/create', $event['request']['referer']);
        $this->assertSame('Mozilla/5.0', $event['request']['headers']['User-Agent']);
        $this->assertSame(['note', 'items'], $event['request']['body_fields']);
        // Body values are not sent (surrounding code lines left out - this test's source contains them).
        $withoutSource = $event;
        unset($withoutSource['exception']);
        $this->assertStringNotContainsString('Doprava zdarma', (string) json_encode($withoutSource, JSON_UNESCAPED_UNICODE));
        $this->assertSame(['id' => '3'], $event['user'], 'Without KLAXON_SEND_USER_PII only the ID.');
        $this->assertSame('orders.store', $event['tags']['route']);
        $this->assertArrayNotHasKey('console', $event);
    }

    public function test_name_and_email_of_the_user_are_sent_only_when_allowed(): void
    {
        config()->set('klaxon.send_user_pii', true);
        Route::get('/profile', fn () => throw new RuntimeException('Profil nejde načíst'));

        $this->actingAs(new GenericUser(['id' => 3, 'name' => 'Petr Novák', 'email' => 'petr@example.com']))->get('/profile');

        $this->assertSame(['id' => '3', 'name' => 'Petr Novák', 'email' => 'petr@example.com'], $this->onlyEvent()['user']);
    }

    public function test_a_livewire_update_names_the_component_and_the_called_method(): void
    {
        Route::post('/livewire/update', fn () => throw new RuntimeException('SQLSTATE[23000]: Integrity constraint violation: 1452'))
            ->name('livewire.update');

        $snapshot = json_encode([
            'data' => ['data' => [['customer_id' => 12], ['s' => 'arr']]],
            'memo' => ['id' => 'abc', 'name' => 'app.filament.resources.order-resource.pages.create-order', 'path' => 'orders/create', 'method' => 'GET'],
            'checksum' => 'x',
        ]);

        $this->actingAs(new GenericUser(['id' => 3]))
            ->withHeaders(['Referer' => 'https://vnt.example.cz/orders/create', 'X-Livewire' => 'true'])
            ->postJson('/livewire/update', [
                '_token' => 'abc',
                'components' => [
                    ['snapshot' => $snapshot, 'updates' => ['data.note' => 'x'], 'calls' => [['path' => '', 'method' => 'create', 'params' => []]]],
                ],
            ]);

        $event = $this->onlyEvent();
        $this->assertSame('app.filament.resources.order-resource.pages.create-order', $event['tags']['livewire.component']);
        $this->assertSame('create', $event['tags']['livewire.method']);
        $this->assertSame('livewire.update', $event['request']['route']);
        $this->assertSame('https://vnt.example.cz/orders/create', $event['request']['referer']);
        $this->assertSame(['id' => '3'], $event['user']);
        $this->assertSame(['_token', 'components'], $event['request']['body_fields']);
    }

    public function test_a_livewire_update_without_a_call_is_a_property_update(): void
    {
        Route::post('/livewire/update', fn () => throw new RuntimeException('Chyba při změně pole'));

        $snapshot = json_encode(['memo' => ['name' => 'orders-table']]);
        $this->postJson('/livewire/update', ['components' => [['snapshot' => $snapshot, 'updates' => ['search' => 'x'], 'calls' => []]]]);

        $this->assertSame('orders-table', $this->onlyEvent()['tags']['livewire.component']);
        $this->assertSame('$set', $this->onlyEvent()['tags']['livewire.method']);
    }
}
