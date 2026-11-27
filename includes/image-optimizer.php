<?php

/*
 * Validate, resize and convert an uploaded article image to WebP.
 * Returns a project-relative path suitable for articles.featured_image.
 */

function optimizeArticleImage(array $file): string
{
    // ========================================
    // CHECK SERVER IMAGE SUPPORT
    // ========================================

    if (!extension_loaded('gd') || !function_exists('imagewebp')) {
        throw new RuntimeException(
            'Image optimisation is unavailable. Please contact the site administrator.'
        );
    }

    if (!class_exists('finfo')) {
        throw new RuntimeException(
            'The server cannot validate uploaded image types.'
        );
    }

    // ========================================
    // VALIDATE UPLOAD STRUCTURE AND STATUS
    // ========================================

    if (
        !isset($file['error']) ||
        !is_int($file['error']) ||
        !isset($file['tmp_name']) ||
        !is_string($file['tmp_name'])
    ) {
        throw new RuntimeException('Invalid image upload.');
    }

    if ($file['error'] !== UPLOAD_ERR_OK) {
        $messages = [
            UPLOAD_ERR_INI_SIZE => 'The image exceeds the server upload limit.',
            UPLOAD_ERR_FORM_SIZE => 'The image exceeds the permitted upload size.',
            UPLOAD_ERR_PARTIAL => 'The image was only partially uploaded.',
            UPLOAD_ERR_NO_FILE => 'Please select an image to upload.',
            UPLOAD_ERR_NO_TMP_DIR => 'The server temporary upload folder is missing.',
            UPLOAD_ERR_CANT_WRITE => 'The server could not save the uploaded image.',
            UPLOAD_ERR_EXTENSION => 'A server extension stopped the image upload.',
        ];

        throw new RuntimeException(
            $messages[$file['error']] ?? 'Image upload failed. Please try again.'
        );
    }

    $temporaryPath = $file['tmp_name'];

    if ($temporaryPath === '' || !is_uploaded_file($temporaryPath)) {
        throw new RuntimeException(
            'The uploaded image could not be verified. Please try again.'
        );
    }

    $actualSize = filesize($temporaryPath);

    if ($actualSize === false || $actualSize <= 0 || $actualSize > 5 * 1024 * 1024) {
        throw new RuntimeException('Image must not exceed 5MB.');
    }

    // ========================================
    // VALIDATE REAL FILE TYPE
    // ========================================

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mimeType = $finfo->file($temporaryPath);

    $allowedTypes = [
        'image/jpeg',
        'image/png',
        'image/webp'
    ];

    if (!is_string($mimeType) || !in_array($mimeType, $allowedTypes, true)) {
        throw new RuntimeException(
            'Only valid JPG, PNG and WEBP images are allowed.'
        );
    }

    $imageInfo = @getimagesize($temporaryPath);

    if (
        $imageInfo === false ||
        !isset($imageInfo[0], $imageInfo[1], $imageInfo['mime']) ||
        $imageInfo['mime'] !== $mimeType
    ) {
        throw new RuntimeException('The uploaded file is not a valid image.');
    }

    $width = (int) $imageInfo[0];
    $height = (int) $imageInfo[1];

    // Limit decoded pixel count to reduce memory-exhaustion risk.
    if (
        $width < 1 ||
        $height < 1 ||
        $width > 12000 ||
        $height > 12000 ||
        ($width * $height) > 20000000
    ) {
        throw new RuntimeException(
            'Image dimensions are too large. Please upload a smaller image.'
        );
    }

    // ========================================
    // DECODE IMAGE
    // ========================================

    $imageData = file_get_contents($temporaryPath);

    if ($imageData === false) {
        throw new RuntimeException('Unable to read the uploaded image.');
    }

    $source = @imagecreatefromstring($imageData);
    unset($imageData);

    if ($source === false) {
        throw new RuntimeException(
            'The image could not be processed. Please try another file.'
        );
    }

    $destinationImage = null;
    $destinationPath = null;

    try {

        // ========================================
        // APPLY JPEG CAMERA ORIENTATION
        // ========================================

        if ($mimeType === 'image/jpeg' && function_exists('exif_read_data')) {
            $exif = @exif_read_data($temporaryPath);
            $orientation = is_array($exif)
                ? (int) ($exif['Orientation'] ?? 1)
                : 1;

            $rotation = [
                3 => 180,
                6 => -90,
                8 => 90
            ];

            if (isset($rotation[$orientation])) {
                $rotated = @imagerotate($source, $rotation[$orientation], 0);

                if ($rotated !== false) {
                    imagedestroy($source);
                    $source = $rotated;
                }
            }
        }

        // Use the decoded image dimensions after any rotation.
        $width = imagesx($source);
        $height = imagesy($source);

        // ========================================
        // RESIZE WITHOUT ENLARGING
        // ========================================

        $maxDimension = 1600;
        $scale = min(1, $maxDimension / max($width, $height));

        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));

        $destinationImage = imagecreatetruecolor($newWidth, $newHeight);

        if ($destinationImage === false) {
            throw new RuntimeException(
                'Unable to prepare the optimised image.'
            );
        }

        // Preserve transparency for PNG and WebP sources.
        imagealphablending($destinationImage, false);
        imagesavealpha($destinationImage, true);

        $transparent = imagecolorallocatealpha(
            $destinationImage,
            0,
            0,
            0,
            127
        );

        imagefilledrectangle(
            $destinationImage,
            0,
            0,
            $newWidth,
            $newHeight,
            $transparent
        );

        if (!imagecopyresampled(
            $destinationImage,
            $source,
            0,
            0,
            0,
            0,
            $newWidth,
            $newHeight,
            $width,
            $height
        )) {
            throw new RuntimeException(
                'Unable to resize the uploaded image.'
            );
        }

        // ========================================
        // PREPARE SAFE UPLOAD DESTINATION
        // ========================================

        $uploadDirectory = dirname(__DIR__) . '/uploads/articles/';

        if (
            !is_dir($uploadDirectory) &&
            !mkdir($uploadDirectory, 0755, true) &&
            !is_dir($uploadDirectory)
        ) {
            throw new RuntimeException(
                'Unable to prepare the image upload folder.'
            );
        }

        if (!is_writable($uploadDirectory)) {
            throw new RuntimeException(
                'The image upload folder is not writable.'
            );
        }

        // Cryptographically random filename; never use the supplied filename.
        $filename = bin2hex(random_bytes(16)) . '.webp';
        $destinationPath = $uploadDirectory . $filename;

        // Exclusive file creation prevents overwriting an existing file.
        $outputHandle = @fopen($destinationPath, 'x');

        if ($outputHandle === false) {
            throw new RuntimeException(
                'Unable to create the optimised image file.'
            );
        }

        fclose($outputHandle);

        $saved = @imagewebp($destinationImage, $destinationPath, 82);

        if (
            !$saved ||
            !is_file($destinationPath) ||
            filesize($destinationPath) === false ||
            filesize($destinationPath) <= 0
        ) {
            throw new RuntimeException(
                'Unable to save the optimised WebP image.'
            );
        }

        return 'uploads/articles/' . $filename;

    } catch (Throwable $exception) {

        // Remove incomplete output files if processing fails.
        if ($destinationPath !== null && is_file($destinationPath)) {
            @unlink($destinationPath);
        }

        throw $exception;

    } finally {

        if ($source instanceof GdImage) {
            imagedestroy($source);
        }

        if ($destinationImage instanceof GdImage) {
            imagedestroy($destinationImage);
        }
    }
}
