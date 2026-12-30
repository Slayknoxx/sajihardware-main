<?php
declare(strict_types=1);

/**
 * Image uploads for product photos, barcode images and branding logos.
 *
 * Files are stored under public/uploads/<folder>/ with a generated name; the
 * original client filename is never used on disk. Only raster images are
 * accepted so an uploaded file can never be served as executable HTML/JS.
 */

function image_upload_max_bytes(): int
{
    return 2 * 1024 * 1024;
}

/**
 * @return array<string, string> Allowed detected MIME type => extension.
 */
function image_upload_allowed_types(): array
{
    return [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
    ];
}

function image_upload_folder(string $folder): string
{
    $folder = strtolower(trim($folder));
    return in_array($folder, ['products', 'barcodes', 'branding', 'general'], true)
        ? $folder
        : 'general';
}

/**
 * Inspect a file with both getimagesize() and fileinfo. Returns metadata for
 * an allowed raster image or null when the file is missing/not an image.
 *
 * @return array{mime:string,ext:string,width:int,height:int}|null
 */
function image_upload_detect(string $path): ?array
{
    if ($path === '' || !is_file($path)) {
        return null;
    }

    $allowed = image_upload_allowed_types();
    $info = @getimagesize($path);
    if (!is_array($info) || empty($info['mime'])) {
        return null;
    }
    $mime = (string)$info['mime'];
    if (!isset($allowed[$mime])) {
        return null;
    }

    if (class_exists('finfo')) {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $detected = $finfo->file($path);
        if (!is_string($detected) || !isset($allowed[$detected])) {
            return null;
        }
        $mime = $detected;
    }

    return [
        'mime' => $mime,
        'ext' => $allowed[$mime],
        'width' => (int)($info[0] ?? 0),
        'height' => (int)($info[1] ?? 0),
    ];
}

/**
 * Validate a $_FILES entry and return metadata for storing it.
 *
 * @param array<string, mixed> $file Upload array entry.
 * @return array{mime:string,ext:string,width:int,height:int,size:int,tmp_name:string}
 */
function image_upload_validate(array $file): array
{
    $error = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($error !== UPLOAD_ERR_OK) {
        $message = match ($error) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'Image is too large. Maximum size is 2 MB.',
            UPLOAD_ERR_PARTIAL => 'The image upload did not finish. Please try again.',
            UPLOAD_ERR_NO_FILE => 'Choose an image file to upload.',
            default => 'The image could not be uploaded. Please try again.',
        };
        throw new InvalidArgumentException($message);
    }

    $tmp = (string)($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_file($tmp)) {
        throw new InvalidArgumentException('Choose an image file to upload.');
    }

    $size = (int)($file['size'] ?? 0);
    if ($size <= 0) {
        $size = (int)filesize($tmp);
    }
    if ($size <= 0) {
        throw new InvalidArgumentException('The selected image is empty.');
    }
    if ($size > image_upload_max_bytes()) {
        throw new InvalidArgumentException('Image is too large. Maximum size is 2 MB.');
    }

    $detected = image_upload_detect($tmp);
    if ($detected === null) {
        throw new InvalidArgumentException('Only JPG, PNG, WebP, or GIF images can be uploaded.');
    }

    return $detected + ['size' => $size, 'tmp_name' => $tmp];
}

/**
 * Store a validated upload with a generated filename.
 *
 * @param array<string, mixed> $file      $_FILES entry.
 * @param string               $folder    Logical folder (products, barcodes, branding, general).
 * @param array                $user      Actor for the audit log.
 * @param bool                 $uploaded  Require a real PHP HTTP upload.
 * @return array{ok:bool,path:string,url:string,filename:string,mime:string,size:int}
 */
function image_upload_store(array $file, string $folder, array $user = [], bool $requireUploaded = true): array
{
    $validated = image_upload_validate($file);
    if ($requireUploaded && !is_uploaded_file((string)$validated['tmp_name'])) {
        throw new InvalidArgumentException('Choose an image file to upload.');
    }

    $folder = image_upload_folder($folder);
    $dir = rtrim(UPLOAD_PATH, "\\/") . DIRECTORY_SEPARATOR . $folder;
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('The uploads folder is not writable.');
    }

    $filename = date('Ymd-His') . '-' . bin2hex(random_bytes(8)) . '.' . $validated['ext'];
    $destination = $dir . DIRECTORY_SEPARATOR . $filename;
    $moved = $requireUploaded
        ? move_uploaded_file((string)$validated['tmp_name'], $destination)
        : copy((string)$validated['tmp_name'], $destination);
    if (!$moved) {
        throw new RuntimeException('The image could not be saved.');
    }
    @chmod($destination, 0644);

    $webPath = UPLOAD_WEB_PREFIX . '/' . $folder . '/' . $filename;
    audit((string)($user['username'] ?? 'system'), 'UPLOAD_IMAGE', $webPath);

    return [
        'ok' => true,
        'path' => $webPath,
        'url' => $webPath,
        'filename' => $filename,
        'mime' => $validated['mime'],
        'size' => $validated['size'],
    ];
}
