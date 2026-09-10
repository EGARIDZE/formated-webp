<?php
@ini_set('display_errors', '1');
@ini_set('memory_limit', '1024M');
@set_time_limit(90);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';
\CModule::IncludeModule('iblock');
define('WEBP_BATCH_SIZE', 20);
define('WEBP_QUALITY', 90);
define('WEBP_MIN_SIZE', 0);
define('WEBP_DELETE_ORIGINAL', true);
define('WEBP_MAX_MP', 50);
define('WEBP_LOG_FILE', $_SERVER['DOCUMENT_ROOT'] . '/convertImagesToWebP.txt');
define('WEBP_MARK_FAILED', true);
define('WEBP_UPLOAD_DIR', $_SERVER['DOCUMENT_ROOT'] . '/upload');
if (!function_exists('logMessage')) {
    function logMessage($m)
    {
        @file_put_contents(
            WEBP_LOG_FILE,
            "[" . date('Y-m-d H:i:s') . "] $m\n",
            FILE_APPEND
        );
    }
}
function markFailed($filePath)
{
    if (!WEBP_MARK_FAILED) return;
    @touch($filePath . '.failed_webp');
}

function isFailedMarked($filePath)
{
    return file_exists($filePath . '.failed_webp');
}

function findImagesBatch($dir, $limit, &$collected = [], &$count = 0)
{
    if ($count >= $limit) return;
    if (!is_dir($dir)) return;
    $handle = @opendir($dir);
    if (!$handle) return;
    while (false !== ($entry = readdir($handle))) {
        if ($count >= $limit) break;
        if ($entry === '.' || $entry === '..') continue;
        $fullPath = $dir . '/' . $entry;
        if (is_dir($fullPath)) {
            if (stripos($fullPath, 'resize_cache') !== false) {
                continue;
            }
            if (stripos($fullPath, '/learning/') !== false) {
                continue;
            }
            findImagesBatch($fullPath, $limit, $collected, $count);
            continue;
        }
        if (!preg_match('/\.(jpe?g|png)$/i', $fullPath)) {
            continue;
        }
        if (isFailedMarked($fullPath)) {
            continue;
        }
        $collected[] = $fullPath;
        $count++;
        if ($count >= $limit) break;
    }
    closedir($handle);
}

function updateFilePathInDatabase($oldFilePath, $newFilePath)
{
    global $DB;
    if (!$DB) {
        logMessage("WARN no \$DB global, cannot update b_file for $oldFilePath");
        return false;
    }
    $uploadRoot = rtrim($_SERVER['DOCUMENT_ROOT'], '/') . '/upload/';
    $oldRel = ltrim(str_replace($uploadRoot, '', $oldFilePath), '/');
    $newRel = ltrim(str_replace($uploadRoot, '', $newFilePath), '/');
    $oldSub = dirname($oldRel);
    $newSub = dirname($newRel);
    $oldName = basename($oldRel);
    $newName = basename($newRel);
    if ($oldSub === '.' || $newSub === '.') {
        logMessage("INFO skip DB update (file in root upload?): oldSub=$oldSub newSub=$newSub file=$oldFilePath");
        return false;
    }
    $safeOldSub = $DB->ForSql($oldSub);
    $safeNewSub = $DB->ForSql($newSub);
    $safeOld = $DB->ForSql($oldName);
    $safeNew = $DB->ForSql($newName);
    $q = "
        UPDATE b_file
        SET FILE_NAME='{$safeNew}',
            SUBDIR='{$safeNewSub}',
            CONTENT_TYPE='image/webp'
        WHERE SUBDIR='{$safeOldSub}'
          AND FILE_NAME='{$safeOld}'
    ";
    try {
        $result = $DB->Query($q);
        $rows = is_object($result) ? $result->AffectedRowsCount() : 0;
        if ($rows > 0) {
            logMessage("DB UPDATED ({$rows}): {$oldSub}/{$oldName} -> {$newSub}/{$newName}");
            return true;
        }
        logMessage("DB NO MATCH (0 rows affected): {$oldSub}/{$oldName} -> {$newSub}/{$newName}");
        return false;
    } catch (\Throwable $e) {
        logMessage("DB ERROR: " . $e->getMessage() . " [for $oldFilePath]");
        return false;
    }
}

function processImage($filePath)
{
    if (!is_readable($filePath)) {
        logMessage("SKIP not readable: $filePath");
        markFailed($filePath);
        return false;
    }
    $size = @filesize($filePath);
    if ($size === false) {
        logMessage("SKIP cannot filesize(): $filePath");
        markFailed($filePath);
        return false;
    }
    if ($size < WEBP_MIN_SIZE) {
        logMessage("SKIP too small {$size}B (< " . WEBP_MIN_SIZE . "): $filePath");
        return true;
    }
    $info = @getimagesize($filePath);
    if (!$info) {
        logMessage("SKIP getimagesize() fail: $filePath");
        markFailed($filePath);
        return false;
    }
    $width = (int)($info[0] ?? 0);
    $height = (int)($info[1] ?? 0);
    $type = (int)($info[2] ?? 0);
    $mp = ($width * $height) / 1000000.0;
    if ($mp > WEBP_MAX_MP) {
        logMessage("SKIP too big {$width}x{$height} (~" . round($mp, 2) . "MP > " . WEBP_MAX_MP . "MP): $filePath");
        markFailed($filePath);
        return false;
    }
    if ($type === IMAGETYPE_WEBP) {
        $webpFile = preg_replace('/\.(jpe?g|png)$/i', '.webp', $filePath);
        $dir = dirname($webpFile);
        if (!is_writable($dir)) {
            logMessage("SKIP masqueraded WEBP (dir not writable): $dir for $filePath");
            markFailed($filePath);
            return false;
        }
        if (file_exists($webpFile)) {
            if (!updateFilePathInDatabase($filePath, $webpFile)) {
                logMessage("SKIP masqueraded WEBP (DB update not confirmed): $filePath");
                markFailed($filePath);
                return false;
            }
            if (WEBP_DELETE_ORIGINAL && file_exists($filePath)) {
                if (@unlink($filePath)) {
                    logMessage("DELETED ORIGINAL (masqueraded WEBP): $filePath");
                } else {
                    logMessage("CANNOT DELETE ORIGINAL (masqueraded WEBP): $filePath");
                }
            }
            logMessage("ALREADY WEBP ON DISK (masqueraded): $filePath -> $webpFile");
            return true;
        }
        if (@rename($filePath, $webpFile)) {
            if (!updateFilePathInDatabase($filePath, $webpFile)) {
                @rename($webpFile, $filePath);
                logMessage("ROLLED BACK rename (DB update not confirmed): $filePath");
                markFailed($filePath);
                return false;
            }
            logMessage("RENAMED masqueraded WEBP: $filePath -> $webpFile");
            return true;
        }
        if (@copy($filePath, $webpFile) && file_exists($webpFile) && @filesize($webpFile) > 0) {
            if (!updateFilePathInDatabase($filePath, $webpFile)) {
                @unlink($webpFile);
                logMessage("ROLLED BACK copy (DB update not confirmed): $filePath");
                markFailed($filePath);
                return false;
            }
            if (WEBP_DELETE_ORIGINAL && file_exists($filePath)) {
                @unlink($filePath);
            }
            logMessage("COPIED masqueraded WEBP: $filePath -> $webpFile");
            return true;
        }
        @unlink($webpFile);
        logMessage("FAIL fix masqueraded WEBP: $filePath");
        markFailed($filePath);
        return false;
    }
    if ($type != IMAGETYPE_JPEG && $type != IMAGETYPE_PNG) {
        logMessage("SKIP unsupported type ($type): $filePath");
        return true;
    }
    $webpFile = preg_replace('/\.(jpe?g|png)$/i', '.webp', $filePath);
    $dir = dirname($webpFile);
    if (file_exists($webpFile)) {
        if (!updateFilePathInDatabase($filePath, $webpFile)) {
            logMessage("SKIP already-converted pair (DB update not confirmed): $filePath");
            markFailed($filePath);
            return false;
        }
        logMessage("ALREADY WEBP EXISTS: $filePath -> $webpFile");
        if (WEBP_DELETE_ORIGINAL && file_exists($filePath)) {
            if (@unlink($filePath)) {
                logMessage("DELETED ORIGINAL (late cleanup): $filePath");
            } else {
                logMessage("CANNOT DELETE ORIGINAL (late cleanup): $filePath");
            }
        }
        return true;
    }
    if (!is_writable($dir)) {
        logMessage("SKIP not writable dir: $dir (for $filePath)");
        markFailed($filePath);
        return false;
    }
    if ($type == IMAGETYPE_JPEG) {
        $img = @imagecreatefromjpeg($filePath);
    } else {
        $img = @imagecreatefrompng($filePath);
        if ($img) {
            // Палитровые (indexed) PNG нужно перевести в truecolor,
            // иначе imagewebp() падает с "Palette image not supported by webp"
            if (!imageistruecolor($img)) {
                @imagepalettetotruecolor($img);
            }
            @imagealphablending($img, true);
            @imagesavealpha($img, true);
        }
    }
    if (!$img) {
        logMessage("SKIP cannot create GD image (OOM or corrupted?): $filePath");
        markFailed($filePath);
        return false;
    }
    $ok = @imagewebp($img, $webpFile, WEBP_QUALITY);
    @imagedestroy($img);
    if (!$ok || !file_exists($webpFile)) {
        logMessage("FAIL imagewebp() for $filePath");
        @unlink($webpFile);
        markFailed($filePath);
        return false;
    }
    if (!updateFilePathInDatabase($filePath, $webpFile)) {
        @unlink($webpFile);
        logMessage("ROLLED BACK conversion (DB update not confirmed): $filePath");
        markFailed($filePath);
        return false;
    }
    if (WEBP_DELETE_ORIGINAL && file_exists($filePath)) {
        if (@unlink($filePath)) {
            logMessage("DELETED ORIGINAL: $filePath");
        } else {
            logMessage("CANNOT DELETE ORIGINAL: $filePath");
        }
    }
    logMessage("OK converted: $filePath -> $webpFile");
    return true;
}

function processSingleBatch()
{
    if (!is_dir(WEBP_UPLOAD_DIR)) {
        logMessage("Upload dir not found: " . WEBP_UPLOAD_DIR);
        return [false, 0, 0];
    }
    logMessage("=== NEW SESSION STARTED (WEB) ===");
    logMessage("Scanning upload directory...");
    $files = [];
    $count = 0;
    findImagesBatch(WEBP_UPLOAD_DIR, WEBP_BATCH_SIZE, $files, $count);
    if (empty($files)) {
        logMessage("✅ NO MORE IMAGES TO CONVERT (or all remaining are marked failed)");
        return [true, 0, 0];
    }
    logMessage("Found " . count($files) . " images to process");
    $successCount = 0;
    foreach ($files as $filePath) {
        if (processImage($filePath)) {
            $successCount++;
        }
    }
    logMessage("Processed: $successCount/" . count($files) . " files");
    return [true, $successCount, count($files)];
}

list($ok, $done, $total) = processSingleBatch();
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8"/>
    <title>WebP Converter batch</title>
    <?php if ($total > 0 && $done > 0) { ?>
        <meta http-equiv="refresh" content="2">
    <?php } ?>
    <style>
        body {
            font-family: sans-serif;
            background: #111;
            color: #eee;
            padding: 20px;
        }

        .box {
            background: #222;
            border-radius: 8px;
            padding: 20px;
            max-width: 500px;
        }

        h1 {
            font-size: 18px;
            margin-top: 0;
            color: #7bf;
        }

        code {
            color: #9f9;
            white-space: pre-wrap;
            font-size: 13px;
        }

        .btn {
            display: inline-block;
            background: #7bf;
            color: #000;
            padding: 8px 12px;
            border-radius: 4px;
            text-decoration: none;
            font-weight: bold;
        }
    </style>
</head>
<body>
<div class="box">
    <h1>WebP batch result</h1>
    <p>Обработано в этом прогоне: <strong><?php echo (int)$done; ?>/<?php echo (int)$total; ?></strong></p>
    <p>Лог: <code><?php echo WEBP_LOG_FILE; ?></code></p>
    <p>
        <a class="btn" href="?run=1">Запустить ещё раз</a>
    </p>
    <?php if ($total === 0) { ?>
        <p>Судя по всему, новых файлов нет (или остались только проблемные / без прав / слишком огромные).</p>
    <?php } elseif ($done === 0) { ?>
        <p>Взяли <?php echo (int)$total; ?> файлов, но ни один не удалось обработать.<br>
            Смотри подробности в логе — скорее всего либо нет прав на запись, либо файлы слишком большие или повреждены.
        </p>
    <?php } else { ?>
        <p>Страница сама обновится и продолжит обрабатывать партию. Если не обновилась — нажми кнопку.</p>
    <?php } ?>
</div>
</body>
</html>
