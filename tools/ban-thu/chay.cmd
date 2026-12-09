@echo off
rem Chạy bản thử ở http://localhost:8020 (DB tiktok_auto_staging, xem lam-moi.ps1). Không queue/scheduler: không đăng bài thật.
cd /d "%~dp0..\.."
set APP_ENV=staging
runtime\php\php.exe artisan serve --host=127.0.0.1 --port=8020
