@echo off
rem Starts the site (serve), queue worker and Vite together using PHP 8.3.
setlocal
set "PATH=D:\OSPanel2\modules\php\PHP_8.3;%PATH%"
cd /d "%~dp0"
php artisan dev %*
rem Vite leaves public\hot behind when stopped abruptly, which makes the site load scripts from a dead server (blank page).
if exist "public\hot" del /q "public\hot"
