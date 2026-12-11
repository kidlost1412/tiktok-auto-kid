<?php

declare(strict_types=1);

use App\Fork\AutoPost\Models\AutoVideo;
use App\Fork\AutoPost\Rieng\RiengScanner;

$mk = fn (array $a): AutoVideo => AutoVideo::create($a + [
    'hash' => bin2hex(random_bytes(16)), 'path' => 'C:/x/'.bin2hex(random_bytes(4)).'.mp4', 'batch_date' => '2026-12-01',
    'file_name' => 'a.mp4', 'status' => 'new',
]);

test('a Kho riêng copy of an unposted Xưởng video takes over; posted originals stay duplicates', function () use ($mk): void {
    $hubNew = $mk(['source' => 'hub', 'hub_id' => 'h1']);
    $hubPosted = $mk(['source' => 'hub', 'hub_id' => 'h2', 'status' => 'posted', 'post_id' => null]);
    $copy = $mk(['source' => 'rieng', 'meta' => ['duplicate_of' => $hubNew->id]]);
    $orphan = $mk(['source' => 'rieng', 'meta' => ['duplicate_of' => 999999]]);
    $realDup = $mk(['source' => 'rieng', 'meta' => ['duplicate_of' => $hubPosted->id]]);

    expect((new RiengScanner)->adoptHubCopies())->toBe(2);

    expect($copy->fresh()->meta)->not->toHaveKey('duplicate_of')->and($copy->fresh()->meta['from_hub_id'])->toBe('h1')
        ->and($hubNew->fresh()->status)->toBe('skipped')->and($hubNew->fresh()->skip_reason)->toBe('Đã chuyển sang Kho riêng')
        ->and($orphan->fresh()->meta)->not->toHaveKey('duplicate_of')
        ->and($realDup->fresh()->meta['duplicate_of'])->toBe($hubPosted->id)
        ->and($hubPosted->fresh()->status)->toBe('posted');
});
