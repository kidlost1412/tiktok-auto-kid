<?php

declare(strict_types=1);

use App\Fork\AutoPost\ExplorerLauncher;
use App\Fork\AutoPost\Models\AutoVideo;
use App\Models\Account;
use App\Models\User;
use App\Models\Workspace;

/** Bản giả: ghi lại tham số, không mở Explorer thật. */
function fakeExplorer(): object
{
    $fake = new class extends ExplorerLauncher
    {
        /** @var list<list<string>> */
        public array $calls = [];

        public function run(array $args): void
        {
            $this->calls[] = $args;
        }
    };
    app()->instance(ExplorerLauncher::class, $fake);

    return $fake;
}

function folderOwner(): User
{
    $account = Account::factory()->create();
    $owner = User::factory()->create(['account_id' => $account->id]);
    $account->update(['owner_id' => $owner->id]);
    $owner->update(['current_workspace_id' => Workspace::factory()->create(['account_id' => $account->id, 'user_id' => $owner->id])->id]);

    return $owner;
}

function folderVideo(string $path): AutoVideo
{
    return AutoVideo::create(['hash' => hash('sha256', $path.random_bytes(4)), 'path' => $path, 'file_name' => basename($path), 'status' => 'new', 'batch_date' => '2026-12-01']);
}

test('opens Explorer with the file selected, using the path from the DB only', function () {
    $dir = sys_get_temp_dir().'/open-folder-'.bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents($dir.'/a.mp4', 'x');
    $video = folderVideo($dir.'/a.mp4');
    $fake = fakeExplorer();

    // Đường dẫn do request gửi lên bị bỏ qua.
    $this->actingAs(folderOwner())->postJson("/auto/videos/{$video->id}/mo-thu-muc", ['path' => 'C:/Windows/System32/cmd.exe'])
        ->assertOk()->assertJson(['ok' => true]);

    expect($fake->calls)->toBe([['/select,'.str_replace('/', '\\', $dir.'/a.mp4')]]);
});

test('a missing file opens the nearest existing parent folder and says so', function () {
    $dir = sys_get_temp_dir().'/open-folder-'.bin2hex(random_bytes(4));
    mkdir($dir);
    $video = folderVideo($dir.'/da-dang/b.mp4');
    $fake = fakeExplorer();

    $this->actingAs(folderOwner())->postJson("/auto/videos/{$video->id}/mo-thu-muc")
        ->assertOk()->assertJson(['ok' => true])->assertJsonPath('message', fn ($m) => str_contains((string) $m, 'không còn'));

    expect($fake->calls)->toBe([[str_replace('/', '\\', $dir)]]);
});

test('an empty path is refused and opens nothing', function () {
    $video = folderVideo('');
    $video->update(['path' => '']);
    $fake = fakeExplorer();

    $this->actingAs(folderOwner())->postJson("/auto/videos/{$video->id}/mo-thu-muc")->assertStatus(422)->assertJson(['ok' => false]);

    expect($fake->calls)->toBe([]);
});

test('only the account owner may open a folder', function () {
    $video = folderVideo(sys_get_temp_dir().'/x.mp4');
    $fake = fakeExplorer();
    $member = User::factory()->create(['account_id' => folderOwner()->account_id]);

    $this->actingAs($member)->postJson("/auto/videos/{$video->id}/mo-thu-muc")->assertForbidden();

    expect($fake->calls)->toBe([]);
});

test('explorer command line quotes only the path so /select works with spaces', function () {
    expect(App\Fork\AutoPost\ExplorerLauncher::commandLine(['/select,D:\TikTok Auto Kid\a b.mp4']))
        ->toBe('explorer.exe /select,"D:\TikTok Auto Kid\a b.mp4"')
        ->and(App\Fork\AutoPost\ExplorerLauncher::commandLine(['D:\TikTok Auto Kid']))
        ->toBe('explorer.exe "D:\TikTok Auto Kid"');
});
