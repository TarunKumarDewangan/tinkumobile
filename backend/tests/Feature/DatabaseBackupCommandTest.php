<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Services\DatabaseBackupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * backup:database sends the backup file to the Telegram channel (split when
 * over Telegram's size limit). The dump itself needs MySQL, so it's faked
 * here; the dump/restore round trip is checked against a real MySQL server.
 */
class DatabaseBackupCommandTest extends TestCase
{
    use RefreshDatabase;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        Setting::create(['key' => 'TELEGRAM_BOT_TOKEN', 'value' => 'test-bot']);
        Setting::create(['key' => 'TELEGRAM_CHANNEL_ID', 'value' => '-100123']);
        $this->file = sys_get_temp_dir() . '/tinkumobile-backup-test.sql.gz';
        file_put_contents($this->file, gzencode("SET NAMES utf8mb4;\n"));
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    private function fakeBackup(int $splitAt = 45 * 1024 * 1024): void
    {
        $file = $this->file;
        $this->app->instance(DatabaseBackupService::class, new class($file, $splitAt) extends DatabaseBackupService {
            public function __construct(private string $f, private int $at) {}
            public function create(?string $path = null): array
            {
                return ['path' => $this->f, 'tables' => 60, 'rows' => 9270, 'bytes' => filesize($this->f)];
            }
            public function split(string $path, int $maxBytes = 0): array
            {
                return parent::split($path, $this->at);
            }
            public function prune(int $keep = 7): void {}
        });
    }

    public function test_sends_the_backup_file_to_the_channel()
    {
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $this->fakeBackup();

        $this->artisan('backup:database')->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(fn($req) => str_contains($req->url(), '/bottest-bot/sendDocument')
            && collect($req->data())->contains(fn($p) => ($p['name'] ?? null) === 'chat_id' && $p['contents'] === '-100123')
            && collect($req->data())->contains(fn($p) => ($p['name'] ?? null) === 'document' && $p['filename'] === 'tinkumobile-backup-test.sql.gz'));
    }

    public function test_big_backup_goes_in_parts_that_join_back_to_the_same_file()
    {
        file_put_contents($this->file, random_bytes(2500));
        Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
        $this->fakeBackup(1000);

        $original = file_get_contents($this->file);
        $parts = (new DatabaseBackupService)->split($this->file, 1000);
        $this->assertCount(3, $parts);
        $this->assertSame($original, implode('', array_map('file_get_contents', $parts)));
        array_map('unlink', $parts);

        $this->artisan('backup:database')->assertSuccessful();
        Http::assertSentCount(3);
        $this->assertFileDoesNotExist($this->file . '.part1'); // parts are cleaned up after sending
    }

    public function test_tells_the_owner_when_sending_fails()
    {
        Setting::create(['key' => 'TELEGRAM_CHAT_ID', 'value' => '555']);
        Http::fake([
            'api.telegram.org/*/sendDocument' => Http::response(['ok' => false], 413),
            'api.telegram.org/*/sendMessage' => Http::response(['ok' => true]),
        ]);
        $this->fakeBackup();

        $this->artisan('backup:database')->assertSuccessful();
        Http::assertSent(fn($req) => str_contains($req->url(), '/sendMessage') && str_contains($req['text'] ?? '', 'could not be sent'));
    }
}
