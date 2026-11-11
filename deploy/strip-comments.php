<?php
/**
 * حذف توضیحات از فایل‌های JS و CSS نسخه نصب‌شده روی سرور
 *
 *   php deploy/strip-comments.php /var/www/chatroom
 *
 * فقط روی کپی نصب‌شده اجرا می‌شود؛ فایل‌های مخزن توضیحاتشان را نگه می‌دارند.
 * رشته‌ها، template literal و regex جاوااسکریپت دست‌نخورده می‌مانند.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit();
}

/**
 * @param string $src
 * @return string
 */
function stripJsComments($src) {
    $out = '';
    $length = strlen($src);
    $i = 0;
    $last = '';
    while ($i < $length) {
        $char = $src[$i];
        $next = $i + 1 < $length ? $src[$i + 1] : '';

        if ($char === '/' && $next === '/') {
            while ($i < $length && $src[$i] !== "\n") {
                $i++;
            }
            continue;
        }
        if ($char === '/' && $next === '*') {
            $end = strpos($src, '*/', $i + 2);
            $i = $end === false ? $length : $end + 2;
            $out .= ' ';
            continue;
        }
        if ($char === '"' || $char === "'" || $char === '`') {
            $j = $i + 1;
            while ($j < $length && $src[$j] !== $char) {
                if ($src[$j] === '\\') {
                    $j++;
                }
                $j++;
            }
            $out .= substr($src, $i, $j - $i + 1);
            $i = $j + 1;
            $last = $char;
            continue;
        }
        if ($char === '/') {
            // regex فقط جایی می‌آید که عملوند انتظار می‌رود؛ بعد از شناسه یا پرانتز بسته، تقسیم است
            $isRegex = $last === '' || strpos('(,=:[!&|?{};+-*%<>~^', $last) !== false
                || preg_match('/(?:^|[^\w$])(?:return|typeof|case|in|of|new|delete|void|throw|yield|await)\s*$/', $out);
            if ($isRegex) {
                $j = $i + 1;
                $inClass = false;
                while ($j < $length) {
                    $c = $src[$j];
                    if ($c === '\\') {
                        $j += 2;
                        continue;
                    }
                    if ($c === "\n") {
                        break;
                    }
                    if ($c === '[') {
                        $inClass = true;
                    } elseif ($c === ']') {
                        $inClass = false;
                    } elseif ($c === '/' && !$inClass) {
                        break;
                    }
                    $j++;
                }
                $j++;
                while ($j < $length && ctype_alpha($src[$j])) {
                    $j++;
                }
                $out .= substr($src, $i, $j - $i);
                $i = $j;
                $last = '/';
                continue;
            }
        }
        $out .= $char;
        if (!ctype_space($char)) {
            $last = $char;
        }
        $i++;
    }
    return $out;
}

/**
 * @param string $src
 * @return string
 */
function stripCssComments($src) {
    $out = '';
    $length = strlen($src);
    $i = 0;
    while ($i < $length) {
        $char = $src[$i];
        if ($char === '/' && ($src[$i + 1] ?? '') === '*') {
            $end = strpos($src, '*/', $i + 2);
            $i = $end === false ? $length : $end + 2;
            continue;
        }
        if ($char === '"' || $char === "'") {
            $j = $i + 1;
            while ($j < $length && $src[$j] !== $char) {
                if ($src[$j] === '\\') {
                    $j++;
                }
                $j++;
            }
            $out .= substr($src, $i, $j - $i + 1);
            $i = $j + 1;
            continue;
        }
        $out .= $char;
        $i++;
    }
    return $out;
}

/**
 * خط‌های خالی و فاصله انتهای خط حذف می‌شود
 * @param string $text
 * @return string
 */
function tidyLines($text) {
    // \R بدون حالت UTF-8 بایت 0x85 را هم خط جدید می‌گیرد که داخل حروف فارسی هست
    $lines = array_filter(array_map(function ($line) { return rtrim($line, " \t"); }, preg_split('/\r\n|\n|\r/', $text)), function ($line) {
        return trim($line) !== '';
    });
    return implode("\n", $lines) . "\n";
}

$root = rtrim($argv[1] ?? '', '/');
if ($root === '' || !is_dir("$root/assets")) {
    fwrite(STDERR, "Usage: php deploy/strip-comments.php APP_DIR\n");
    exit(1);
}

$files = array_merge(glob("$root/assets/js/*.js"), glob("$root/assets/css/*.css"), is_file("$root/sw.js") ? ["$root/sw.js"] : []);
foreach ($files as $file) {
    $src = file_get_contents($file);
    $clean = tidyLines(substr($file, -3) === '.js' ? stripJsComments($src) : stripCssComments($src));
    file_put_contents($file, $clean);
}
fwrite(STDOUT, 'Stripped comments from ' . count($files) . " file(s).\n");
