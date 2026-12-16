<?php

namespace Tekkenking\Sheetload\Tests;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tekkenking\Sheetload\Events\BlockSaved;
use Tekkenking\Sheetload\Events\FileChecked;
use Tekkenking\Sheetload\Events\FileFailed;
use Tekkenking\Sheetload\Events\FileLoaded;
use Tekkenking\Sheetload\Events\FileQueued;
use Tekkenking\Sheetload\OnBadRow;
use Tekkenking\Sheetload\Sheetload;

class EventTest extends TestCase
{
    private const ALL = [FileQueued::class, FileChecked::class, BlockSaved::class, FileLoaded::class, FileFailed::class];

    /** @var list<array> what was heard, and what the upload said then */
    private array $heard = [];

    private function listen(): void
    {
        foreach (self::ALL as $event) {
            Event::listen($event, function (object $event) {
                $upload = $event->upload->fresh();
                $this->heard[] = [class_basename($event), $upload->status, $upload->rows_read, ...($event instanceof BlockSaved ? [$event->read, $event->added, $event->repeated] : [])];
            });
        }
    }

    public function test_a_file_that_loads(): void
    {
        $this->listen();
        config(['sheetload.block' => 2]);
        ImportCustomers::$onBad = OnBadRow::Skip;
        Sheetload::queue($this->sheet([['A', 'x'], ['A', 'x'], ['B', null], ['C', 'x'], ['D', 'x']]), ImportCustomers::class);
        $this->run1();

        $this->assertSame([
            ['FileQueued', 'waiting', 0],
            ['FileChecked', 'checking', 0],
            ['BlockSaved', 'loading', 2, 2, 1, 1],
            ['BlockSaved', 'loading', 4, 2, 1, 0],
            ['BlockSaved', 'loading', 5, 1, 1, 0],
            ['FileLoaded', 'done', 5],
        ], $this->heard);
    }

    public function test_a_file_that_fails_and_is_tried_again(): void
    {
        $this->listen();
        ImportCustomers::$onBad = OnBadRow::Refuse;
        Sheetload::queue($path = $this->sheet([['A', null]]), ImportCustomers::class);
        $this->run1();
        $this->assertSame([['FileQueued', 'waiting', 0], ['FileChecked', 'checking', 0], ['FileFailed', 'failed', 0]], $this->heard);

        $this->heard = [];
        $this->upload()->retry();
        $this->upload()->retry();
        $this->assertSame([['FileQueued', 'waiting', 0]], $this->heard);

        $this->upload()->update(['status' => 'loading', 'attempts' => 3]);
        $this->run1();
        $this->assertSame(['FileFailed', 'failed', 0], $this->heard[1], 'also when it is given up');

        $this->heard = [];
        Storage::disk('local')->delete($this->upload()->path);
        Sheetload::queue($path, ImportCustomers::class);
        $this->assertSame([['FileQueued', 'waiting', 0]], $this->heard, 'sent again, and told once');
    }

    public function test_a_listener_or_a_hook_that_fails_changes_nothing(): void
    {
        Exceptions::fake();
        config(['sheetload.block' => 1]);
        foreach (self::ALL as $event) {
            Event::listen($event, fn () => throw new RuntimeException('listener'));
        }
        ImportThatFailsToTell::$unique = [];      // nothing but the saved place keeps rows from being repeated
        Sheetload::queue($this->sheet([['A', 'x'], ['B', 'x']]), ImportThatFailsToTell::class);
        Sheetload::queue($this->sheet([['C', null]]), ImportThatFailsToTell::class);
        Sheetload::queue($this->sheet([['D', 'x']]), ImportThatFailsToTell::class);
        $this->run1();

        $this->assertSame(['done', 'failed', 'done'], [$this->upload(1)->status, $this->upload(2)->status, $this->upload(3)->status]);
        $this->assertSame(['A', 'B', 'D'], $this->codes());
        // 3 queued, 3 blocks, 2 loaded, 1 failed; done() twice and failed() once
        Exceptions::assertReportedCount(12);
    }

    public function test_a_queued_file_is_only_told_of_once_it_is_there_for_others(): void
    {
        $this->listen();
        DB::transaction(function () {
            Sheetload::queue($this->sheet([['A', 'x']]), ImportCustomers::class);
            $this->assertSame([], $this->heard);
        });
        $this->assertSame([['FileQueued', 'waiting', 0]], $this->heard);
    }

    public function test_events_can_go_to_a_queue(): void
    {
        $upload = Sheetload::queue($this->sheet([['A', 'x']]), ImportCustomers::class);
        foreach ([new FileQueued($upload), new FileChecked($upload), new BlockSaved($upload, 3, 2, 1), new FileLoaded($upload), new FileFailed($upload)] as $event) {
            $upload->update(['rows_read' => $upload->rows_read + 1]);
            $back = unserialize(serialize($event));
            $this->assertSame($upload->fresh()->rows_read, $back->upload->rows_read);
        }
        $this->assertSame([3, 2, 1], (function ($e) {
            return [$e->read, $e->added, $e->repeated];
        })(unserialize(serialize(new BlockSaved($upload, 3, 2, 1)))));
    }
}
