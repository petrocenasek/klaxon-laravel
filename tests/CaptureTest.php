<?php

namespace Klaxon\Laravel\Tests;

use DomainException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Klaxon\Laravel\Tests\Concerns\InspectsOutbox;
use LogicException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Capture (spec 7.2): the MessageLogged listener catches reported exceptions as well as manual Log::error, from the
 * configured level (default warning); what Laravel does not report (dontReport, validation, 404) and ignored classes
 * are not sent. Frames per protocol 2.2. A captured error ends up as a SendEvents job in the app queue, no network.
 */
class CaptureTest extends TestCase
{
    use InspectsOutbox;

    public function test_a_reported_exception_lands_in_the_application_queue_without_touching_the_network(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        report(new RuntimeException('Zakázka 42 nejde uložit'));

        $event = $this->onlyEvent();
        $this->assertSame('error', $event['level']);
        $this->assertSame('production', $event['environment']);
        $this->assertSame('1.0.28', $event['release']);
        $this->assertSame('php', $event['platform']);
        $this->assertSame(1, $event['count']);
        $this->assertSame('Zakázka 42 nejde uložit', $event['message']);
        $this->assertSame('RuntimeException', $event['exception'][0]['type']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $event['event_id']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $event['occurred_at']);
        $this->assertSame(PHP_VERSION, $event['runtime']['php']);
        $this->assertSame($this->app->version(), $event['runtime']['laravel']);
        Http::assertNothingSent();
    }

    public function test_the_first_frame_is_the_throw_point_and_names_the_function_it_lies_in(): void
    {
        $line = __LINE__ + 1;
        $exception = new LogicException('Neplatný stav');
        report($exception);

        $frames = $this->onlyEvent()['exception'][0]['frames'];
        $this->assertSame('tests/CaptureTest.php', $frames[0]['file']);
        $this->assertSame($line, $frames[0]['line']);
        $this->assertSame(__FUNCTION__, $frames[0]['function']);
        $this->assertSame(self::class, $frames[0]['class']);
        $this->assertTrue($frames[0]['in_app']);

        // Surrounding code lines: lines[i] is line start_line + i.
        $context = $frames[0]['context'];
        $this->assertSame($line - 5, $context['start_line']);
        $this->assertStringContainsString("new LogicException('Neplatný stav')", $context['lines'][$line - $context['start_line']]);

        // Frames from vendor/ are not application frames and have no surrounding lines.
        $vendor = collect($frames)->first(fn ($frame) => str_starts_with($frame['file'], 'vendor/'));
        $this->assertNotNull($vendor);
        $this->assertFalse($vendor['in_app']);
        $this->assertNull($vendor['context']);
    }

    public function test_a_php_warning_turned_into_an_exception_points_at_the_line_with_the_warning(): void
    {
        try {
            $this->readMissingKey();
        } catch (\ErrorException $exception) {
            report($exception);
        }

        $frame = $this->onlyEvent()['exception'][0]['frames'][0];
        $this->assertSame('readMissingKey', $frame['function']);
        $this->assertSame(self::class, $frame['class']);
        $this->assertSame('tests/CaptureTest.php', $frame['file']);
    }

    public function test_the_exception_chain_goes_from_the_outer_to_the_original_exception(): void
    {
        $original = new \PDOException('SQLSTATE[23000]: Integrity constraint violation: 1452');
        $outer = new RuntimeException('Uložení zakázky selhalo', 0, $original);

        report($outer);

        $chain = $this->onlyEvent()['exception'];
        $this->assertSame(['RuntimeException', 'PDOException'], array_column($chain, 'type'));
        $this->assertNull($chain[0]['code'], 'Code 0 is sent as null.');
    }

    public function test_a_manual_log_error_is_captured_with_its_context(): void
    {
        Log::error('Platba 2026-118 selhala', ['order_id' => 118, 'gateway' => 'gopay']);

        $event = $this->onlyEvent();
        $this->assertSame('Platba 2026-118 selhala', $event['message']);
        $this->assertArrayNotHasKey('exception', $event);
        $this->assertSame(['order_id' => 118, 'gateway' => 'gopay'], $event['context']);
    }

    public function test_messages_below_the_level_are_not_sent_but_kept_as_breadcrumbs(): void
    {
        Log::info('Zakázka uložena do konceptu', ['order_id' => 7]);
        Log::notice('Sklad hlásí nízký stav');

        $this->assertSame([], $this->queuedEvents());

        Log::error('Uložení zakázky selhalo');

        $breadcrumbs = $this->onlyEvent()['breadcrumbs'];
        $this->assertSame(['Zakázka uložena do konceptu', 'Sklad hlásí nízký stav'], array_column($breadcrumbs, 'message'));
        $this->assertSame(['info', 'notice'], array_column($breadcrumbs, 'level'));
        $this->assertSame('log', $breadcrumbs[0]['category']);
        $this->assertSame(['order_id' => 7], $breadcrumbs[0]['data']);
    }

    public function test_warnings_are_sent_by_default_and_the_minimum_level_is_configurable(): void
    {
        Log::warning('Sklad hlásí nízký stav');
        $this->assertSame('warning', $this->onlyEvent()['level']);

        config()->set('klaxon.level', 'error');
        Log::warning('Sklad hlásí nízký stav znovu');
        $this->assertCount(1, $this->queuedEvents(), 'Nothing else was sent below the configured level.');
    }

    public function test_what_laravel_does_not_report_is_not_sent(): void
    {
        report(new NotFoundHttpException('Stránka neexistuje'));
        report(ValidationException::withMessages(['email' => 'Povinné pole']));

        $this->assertSame([], $this->queuedEvents());
    }

    public function test_configured_exception_classes_are_ignored_including_subclasses(): void
    {
        config()->set('klaxon.ignore_exceptions', [LogicException::class]);

        report(new DomainException('Potomek LogicException'));
        report(new InvalidArgumentException('Také potomek'));

        $this->assertSame([], $this->queuedEvents());

        report(new RuntimeException('Tahle se pošle'));
        $this->assertCount(1, $this->queuedEvents());
    }

    public function test_an_explicit_fingerprint_from_the_log_context_groups_different_messages(): void
    {
        Log::error('Synchronizace zakázky 1 vypršela', ['klaxon_fingerprint' => 'orders-sync-timeout']);
        Log::error('Synchronizace zakázky 2 vypršela', ['klaxon_fingerprint' => 'orders-sync-timeout']);

        $event = $this->onlyEvent();
        $this->assertSame('orders-sync-timeout', $event['fingerprint']);
        $this->assertSame(2, $event['count']);
        $this->assertArrayNotHasKey('context', $event, 'The klaxon_fingerprint key is not sent in the context.');
    }

    public function test_a_long_message_is_cut_to_two_kilobytes(): void
    {
        Log::error(str_repeat('ř', 3000));

        $this->assertLessThanOrEqual(2048, strlen($this->onlyEvent()['message']));
        $this->assertStringEndsWith('…', $this->onlyEvent()['message']);
    }

    public function test_an_oversized_event_is_trimmed_below_the_limit(): void
    {
        config()->set('klaxon.limits.event', 20 * 1024);
        $context = [];
        for ($i = 0; $i < 40; $i++) {
            $context['pole'.$i] = str_repeat('x', 1000);
        }

        Log::error('Obří kontext', $context);

        $this->assertLessThanOrEqual(20 * 1024, strlen((string) json_encode($this->onlyEvent())));
        $this->assertSame(['_truncated' => 'context was too large'], $this->onlyEvent()['context']);
    }

    public function test_invalid_utf8_is_replaced_not_lost(): void
    {
        Log::error("Neplatné znaky: \xC3\x28 konec");

        $this->assertSame("Neplatné znaky: \u{FFFD}( konec", $this->onlyEvent()['message']);
    }

    private function readMissingKey(): mixed
    {
        $data = [];

        return $data['chybi'];
    }
}
