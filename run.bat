@echo off
setlocal
cd /d "%~dp0"

where php >nul 2>nul
if errorlevel 1 (
  echo PHP 8.5 is required. Add php.exe to PATH and run this file again.
  pause
  exit /b 1
)

for /f "delims=" %%V in ('php -r "echo PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;"') do set PHP_VERSION=%%V
if not "%PHP_VERSION%"=="8.5" (
  echo This project is configured for PHP 8.5. Found PHP %PHP_VERSION%.
  pause
  exit /b 1
)

rem PHP on Windows often has no php.ini, so openssl/curl/mbstring/zip stay off.
rem Load the extensions that ship next to php.exe; otherwise HTTPS import fails.
for /f "delims=" %%P in ('where php 2^>nul') do if not defined PHP_EXE set "PHP_EXE=%%~fP"
for %%D in ("%PHP_EXE%") do set "PHP_DIR=%%~dpD"
set "PHP_EXT_ARGS="
if exist "%PHP_DIR%ext\php_openssl.dll" set "PHP_EXT_ARGS=%PHP_EXT_ARGS% -d extension=openssl"
if exist "%PHP_DIR%ext\php_curl.dll" set "PHP_EXT_ARGS=%PHP_EXT_ARGS% -d extension=curl"
if exist "%PHP_DIR%ext\php_mbstring.dll" set "PHP_EXT_ARGS=%PHP_EXT_ARGS% -d extension=mbstring"
if exist "%PHP_DIR%ext\php_zip.dll" set "PHP_EXT_ARGS=%PHP_EXT_ARGS% -d extension=zip"
if defined PHP_EXT_ARGS set "PHP_EXT_ARGS=-d extension_dir="%PHP_DIR%ext"%PHP_EXT_ARGS%"

php %PHP_EXT_ARGS% -r "exit((extension_loaded('openssl') || function_exists('curl_init')) ? 0 : 1);" >nul 2>nul
if errorlevel 1 echo Warning: openssl/curl are not loaded; importing pages over HTTPS will not work.

echo Starting the help site. Open http://127.0.0.1:8080/ in your browser.
echo Stop the server with Ctrl+C.
php %PHP_EXT_ARGS% -d upload_max_filesize=1000M -d post_max_size=1050M -d max_input_time=1800 -d max_execution_time=1800 -S 127.0.0.1:8080 -t public
