<?php

declare(strict_types=1);

namespace App\Fork\AutoPost;

use App\Fork\AutoPost\Console\AutoAvatarCommand;
use App\Fork\AutoPost\Console\AutoCleanupCommand;
use App\Fork\AutoPost\Console\AutoIngestCommand;
use App\Fork\AutoPost\Console\AutoPlanCommand;
use App\Fork\AutoPost\Console\AutoStatsCommand;
use App\Fork\AutoPost\Console\RiengAiCommand;
use App\Fork\Http\PerRouteThrottle;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\ServiceProvider;

/** Tự động đăng từ hub sản xuất: lệnh, lịch chạy, route, theo dõi kết quả bài. */
final class AutoPostServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(VideoLibrary::class);
        $this->app->singleton(CaptionService::class);
        // Mỗi đường dẫn một bộ đếm giới hạn (mặc định Laravel đếm chung, trang tự hỏi làm nút khác bị chặn 429).
        $this->app->bind(ThrottleRequests::class, PerRouteThrottle::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../../../database/migrations/fork');

        // Bài đổi trạng thái thì video trong kho cập nhật ngay (fork:auto-plan vẫn đối soát mỗi 5 phút).
        Scheduling\ResultWatcher::register();

        $this->loadRoutesFrom(base_path('routes/fork-auto.php'));
        $this->loadRoutesFrom(base_path('routes/fork-xuong.php'));

        if ($this->app->runningInConsole()) {
            $this->commands([
                AutoIngestCommand::class,
                AutoPlanCommand::class,
                AutoStatsCommand::class,
                AutoCleanupCommand::class,
                AutoAvatarCommand::class,
                RiengAiCommand::class,
            ]);
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command(AutoIngestCommand::class)->everyFiveMinutes()->withoutOverlapping(10)->onOneServer();
            $schedule->command(AutoPlanCommand::class)->everyFiveMinutes()->withoutOverlapping(10)->onOneServer();
            // Kho riêng tự đăng: AI xem video mới (đoán sản phẩm + viết caption); tự bỏ qua khi chưa bật.
            $schedule->command(RiengAiCommand::class)->everyTwoMinutes()->withoutOverlapping(30)->onOneServer()->runInBackground();
            $schedule->command(AutoStatsCommand::class)->hourly()->withoutOverlapping(10)->onOneServer();
            // Kênh chưa có ảnh đại diện: app tự đọc trang công khai (dự phòng cho tiện ích), có giãn cách khi lỗi.
            $schedule->command(AutoAvatarCommand::class)->hourly()->withoutOverlapping(10)->onOneServer()->runInBackground();
            // Mỗi ngày: xoá mp4/json quá hạn lưu giữ trong da-dang.
            $schedule->command(AutoCleanupCommand::class)->dailyAt('03:30')->withoutOverlapping(10)->onOneServer();
        });
    }
}
