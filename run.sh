#!/usr/bin/env sh
set -eu
cd "$(dirname "$0")"

if ! command -v php >/dev/null 2>&1; then
  echo "PHP 8.5 is required; php was not found in PATH." >&2
  exit 1
fi

version="$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;')"
if [ "$version" != "8.5" ]; then
  echo "This project is configured for PHP 8.5; found PHP $version." >&2
  exit 1
fi

url="http://127.0.0.1:8080/"
echo "Starting the help site. Open $url in your browser (stop with Ctrl+C)."

set -- -d upload_max_filesize=1000M -d post_max_size=1050M -d max_input_time=1800 -d max_execution_time=1800
# Load TLS/archive extensions from <php dir>/ext when php.ini does not do it.
php_dir="$(php -r 'echo str_replace("\\", "/", dirname(PHP_BINARY));')"
ext_dir="$php_dir/ext"
missing=""
for ext in openssl curl mbstring zip; do
  if ! php -r "exit(extension_loaded('$ext') ? 0 : 1);" >/dev/null 2>&1 \
    && { [ -f "$ext_dir/php_$ext.dll" ] || [ -f "$ext_dir/$ext.so" ]; }; then
    missing="$missing $ext"
  fi
done
if [ -n "$missing" ]; then
  set -- "$@" -d extension_dir="$ext_dir"
  for ext in $missing; do
    set -- "$@" -d extension="$ext"
  done
fi
if ! php "$@" -r 'exit((extension_loaded("openssl") || function_exists("curl_init")) ? 0 : 1);' >/dev/null 2>&1; then
  echo "Warning: openssl/curl are not loaded; importing pages over HTTPS will not work." >&2
fi
exec php "$@" -S 127.0.0.1:8080 -t public
