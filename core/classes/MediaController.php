<?php
/**
 * Media API Controller
 * Handles media upload, processing, and management
 */

namespace Modular\API;

class MediaController {
    private $db;
    private $uploadDir;
    
    public function __construct($db) {
        $this->db = $db;
        $this->uploadDir = defined('UPLOADS_PATH') ? UPLOADS_PATH : (dirname(dirname(dirname(__DIR__))) . '/public/uploads');
        if (!is_dir($this->uploadDir)) {
            mkdir($this->uploadDir, 0755, true);
        }
    }
    
    public function index() {
        $stmt = $this->db->query("
            SELECT m.*, COALESCE(u.username, u.email, 'Unknown') as uploaded_by_name
            FROM media m
            LEFT JOIN users u ON m.uploaded_by = u.id
            WHERE m.deleted_at IS NULL
            ORDER BY m.created_at DESC
            LIMIT 100
        ");
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $row) { $out[] = $this->decorate($row); }
        return $out;
    }

    public function show($id) {
        $stmt = $this->db->prepare("
            SELECT m.*, COALESCE(u.username, u.email, 'Unknown') as uploaded_by_name
            FROM media m
            LEFT JOIN users u ON m.uploaded_by = u.id
            WHERE m.id = ? AND m.deleted_at IS NULL
        ");
        $stmt->execute([$id]);
        $media = $stmt->fetch(\PDO::FETCH_ASSOC);

        if (!$media) {
            return ['error' => 'Media not found', 'code' => 404];
        }

        return $this->decorate($media);
    }

    /**
     * Normalise a media row for the API: backfill a lightweight thumbnail when
     * missing, decode JSON columns, and expose ABSOLUTE web URLs so the admin
     * previews never break on relative file_path values. `thumb_url` points at a
     * small variant (KB-light) when available; `preview_url` at a medium one.
     */
    private function decorate(array $row): array {
        $this->ensureThumb($row);
        $row['variants'] = json_decode($row['variants'] ?? 'null', true);
        $row['metadata'] = json_decode($row['metadata'] ?? 'null', true);
        $row['tags']     = json_decode($row['tags'] ?? 'null', true);

        $v = is_array($row['variants']) ? $row['variants'] : [];
        $thumb   = $v['thumb']['path']  ?? ($v['small']['path']  ?? ($row['file_path'] ?? ''));
        $preview = $v['medium']['path'] ?? ($v['large']['path']  ?? $thumb);
        $resolve = function ($p) {
            $p = (string) $p;
            if ($p === '') return '';
            if (preg_match('#^(https?:|data:|/)#', $p)) return $p;   // already absolute / external
            $base = defined('UPLOADS_WEB_PATH') ? rtrim(UPLOADS_WEB_PATH, '/') : '/public/uploads';
            return $base . '/' . ltrim($p, '/');
        };
        $row['url']         = $resolve($row['file_path'] ?? '');
        $row['thumb_url']   = $resolve($thumb);
        $row['preview_url'] = $resolve($preview);
        return $row;
    }

    /**
     * Generate small image variants (thumb/small/medium/large) for an image row
     * that has none yet, so the library/gallery previews load KB-light thumbnails
     * instead of the full-size original. Persisted, so it runs once per image.
     */
    private function ensureThumb(array &$row): void {
        if (($row['file_type'] ?? '') !== 'image') return;
        $variants = json_decode($row['variants'] ?? 'null', true);
        if (is_array($variants) && (isset($variants['thumb']) || isset($variants['small']))) return;

        $fp = (string) ($row['file_path'] ?? '');
        if ($fp === '') return;
        $pos = strrpos($fp, '/uploads/');
        $rel = $pos !== false ? substr($fp, $pos + strlen('/uploads/')) : $fp;
        $rel = ltrim(str_replace('..', '', $rel), '/');
        $source = $this->uploadDir . '/' . $rel;
        if ($rel === '' || !is_file($source)) return;

        $subDir = trim(dirname($rel), '/.');
        if ($subDir === '.') $subDir = '';
        try {
            $newVariants = $this->generateImageVariants($source, basename($rel), $subDir);
        } catch (\Throwable $e) {
            return;
        }
        if (!empty($newVariants)) {
            $merged = is_array($variants) ? array_merge($variants, $newVariants) : $newVariants;
            $json = json_encode($merged);
            $this->db->prepare("UPDATE media SET variants = ?, updated_at = NOW() WHERE id = ?")->execute([$json, $row['id']]);
            $row['variants'] = $json;
        }
    }

    /**
     * Update a media item. Currently supports a global crop rect (percentages
     * 0-100) stored on the item: it is saved into metadata.crop and every image
     * variant is regenerated from the cropped source so all usages re-crop.
     */
    public function update($id) {
        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $stmt = $this->db->prepare("SELECT * FROM media WHERE id = ? AND deleted_at IS NULL");
        $stmt->execute([$id]);
        $media = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$media) {
            return ['error' => 'Media not found', 'code' => 404];
        }

        $metadata = json_decode($media['metadata'] ?? 'null', true);
        if (!is_array($metadata)) $metadata = [];

        if (array_key_exists('crop', $input)) {
            $crop = $input['crop'];
            $cropRect = null;
            if (is_array($crop) && isset($crop['w'], $crop['h'])) {
                $cropRect = [
                    'x' => (float)($crop['x'] ?? 0), 'y' => (float)($crop['y'] ?? 0),
                    'w' => (float)$crop['w'], 'h' => (float)$crop['h'],
                ];
                // Remember the chosen image format (preset name) for the field preview.
                $metadata['crop'] = $cropRect;
                if (isset($crop['preset']) && $crop['preset'] !== '') {
                    $metadata['crop']['preset'] = (string)$crop['preset'];
                }
            } else {
                unset($metadata['crop']);
            }

            // Regenerate variants from the (cropped) source for images only.
            if (($media['file_type'] ?? '') === 'image') {
                $source = $this->physicalPath($media['file_path']);
                if ($source && is_file($source)) {
                    $pos = strrpos($media['file_path'], '/uploads/');
                    $rel = $pos !== false ? substr($media['file_path'], $pos + strlen('/uploads/')) : basename($media['file_path']);
                    $subDir = trim(dirname($rel), '/.');
                    $variants = $this->generateImageVariants($source, $media['filename'], $subDir, $cropRect);
                    $upd = $this->db->prepare("UPDATE media SET variants = ?, metadata = ?, updated_at = NOW() WHERE id = ?");
                    $upd->execute([json_encode($variants), json_encode($metadata), $id]);
                    return $this->show($id);
                }
            }
        }

        $upd = $this->db->prepare("UPDATE media SET metadata = ?, updated_at = NOW() WHERE id = ?");
        $upd->execute([json_encode($metadata), $id]);
        return $this->show($id);
    }

    public function upload() {
        $userId = $GLOBALS['current_user']['user_id'] ?? 1;
        
        $maxBytes = defined('MEDIA_MAX_UPLOAD_BYTES') ? (int) MEDIA_MAX_UPLOAD_BYTES : 25 * 1024 * 1024;
        $rawBody = false;
        if (isset($_FILES['file'])) {
            if ($_FILES['file']['error'] !== UPLOAD_ERR_OK) {
                return ['error' => 'File upload failed', 'code' => 400];
            }
            $file = $_FILES['file'];
            $title = $_POST['title'] ?? basename($file['name']);
            $altText = $_POST['alt_text'] ?? '';
            $folderPath = isset($_POST['folder_path']) ? trim((string)$_POST['folder_path']) : null;
        } else {
            // Machine clients send the file itself as the request body (name and alt text in headers
            // or the query string). The body is read with a size cap and its type is sniffed below,
            // exactly like a multipart upload: the Content-Type header is not trusted.
            $header = static function (string $name) {
                $v = $_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $name))] ?? null;
                return $v === null ? null : rawurldecode((string) $v);
            };
            $in = fopen('php://input', 'rb');
            $tmp = tempnam(sys_get_temp_dir(), 'mdlup');
            $out = fopen($tmp, 'wb');
            $size = 0;
            while ($in && !feof($in)) {
                $chunk = fread($in, 65536);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $size += strlen($chunk);
                if ($size > $maxBytes) {
                    fclose($out); @unlink($tmp);
                    return ['error' => 'File is too large (limit ' . round($maxBytes / 1048576) . ' MB)', 'code' => 413];
                }
                fwrite($out, $chunk);
            }
            fclose($out);
            if ($size === 0) {
                @unlink($tmp);
                return ['error' => 'File upload failed', 'code' => 400];
            }
            $rawBody = true;
            $file = ['tmp_name' => $tmp, 'size' => $size, 'name' => basename((string) ($header('X-Filename') ?? $_GET['filename'] ?? 'upload'))];
            $title = (string) ($header('X-Title') ?? $_GET['title'] ?? $file['name']);
            $altText = (string) ($header('X-Alt-Text') ?? $_GET['alt_text'] ?? '');
            $folderPath = isset($_GET['folder_path']) ? trim((string) $_GET['folder_path']) : null;
        }

        // The browser-supplied name and Content-Type are claims, not facts. The type is
        // read from the file's own bytes, only that type is allowed, and the stored
        // extension comes from it: a script can never end up in uploads/ as .php.
        if (($file['size'] ?? 0) > $maxBytes || filesize($file['tmp_name']) > $maxBytes) {
            return ['error' => 'File is too large (limit ' . round($maxBytes / 1048576) . ' MB)', 'code' => 413];
        }
        $allowedTypes = [
            'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp',
            'application/pdf' => 'pdf',
            'audio/mpeg' => 'mp3', 'audio/wav' => 'wav', 'audio/x-wav' => 'wav', 'audio/ogg' => 'ogg',
            'audio/webm' => 'webm', 'audio/flac' => 'flac', 'audio/x-flac' => 'flac', 'audio/aac' => 'aac',
            'audio/mp4' => 'm4a', 'audio/x-m4a' => 'm4a',
        ];
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $detectedType = $finfo->file($file['tmp_name']);
        if (!is_string($detectedType) || !isset($allowedTypes[$detectedType])) {
            if ($rawBody) { @unlink($file['tmp_name']); }
            return ['error' => 'File type not allowed', 'code' => 400];
        }
        if (strpos($detectedType, 'image/') === 0 && @getimagesize($file['tmp_name']) === false) {
            if ($rawBody) { @unlink($file['tmp_name']); }
            return ['error' => 'Invalid image file', 'code' => 400];
        }

        // Generate unique filename, stored under uploads/{year}/{month}/ (WordPress-style)
        $extension = $allowedTypes[$detectedType];
        $subDir = date('Y') . '/' . date('m');
        $destDir = $this->uploadDir . '/' . $subDir;
        if (!is_dir($destDir)) { mkdir($destDir, 0755, true); }
        $filename = uniqid() . '_' . time() . '.' . $extension;
        $filePath = $destDir . '/' . $filename;

        // Move uploaded file
        $moved = $rawBody ? @rename($file['tmp_name'], $filePath) : move_uploaded_file($file['tmp_name'], $filePath);
        if ($moved && $rawBody) { @chmod($filePath, 0644); }
        if (!$moved) {
            if ($rawBody) { @unlink($file['tmp_name']); }
            return ['error' => 'Failed to save file', 'code' => 500];
        }
        
        // Get file info
        $fileSize = filesize($filePath);
        $mimeType = $detectedType;
        $fileType = strpos($mimeType, 'image/') === 0 ? 'image' : (strpos($mimeType, 'audio/') === 0 ? 'audio' : 'file');
        
        $width = null;
        $height = null;
        $variants = [];
        
        // Process image if it's an image
        if ($fileType === 'image') {
            $imageInfo = getimagesize($filePath);
            if ($imageInfo) {
                $width = $imageInfo[0];
                $height = $imageInfo[1];
                
                // Generate variants
                $variants = $this->generateImageVariants($filePath, $filename, $subDir);
            }
        }
        
        // Save to database
        $stmt = $this->db->prepare("
            INSERT INTO media 
            (filename, file_path, file_type, mime_type, file_size, width, height, 
             variants, title, alt_text, folder_path, uploaded_by, created_by, updated_by, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())
        ");
        
        $webBase = defined('UPLOADS_WEB_PATH') ? rtrim(UPLOADS_WEB_PATH, '/') : '/public/uploads';
        $relativePath = $webBase . '/' . $subDir . '/' . $filename;
        $variantsJson = json_encode($variants);
        
        $stmt->execute([
            $filename, $relativePath, $fileType, $mimeType, $fileSize, $width, $height,
            $variantsJson, $title, $altText, $folderPath ?: null, $userId, $userId, $userId
        ]);
        
        $id = $this->db->lastInsertId();
        return $this->show($id);
    }
    
    private function generateImageVariants($sourcePath, $baseFilename, $subDir = '', $cropRect = null) {
        $variants = [];
        $subPath = $subDir !== '' ? '/' . trim($subDir, '/') : '';

        // Load dynamic image size configuration
        if (!function_exists('media_get_image_settings')) {
            require_once dirname(__DIR__) . '/functions/media-settings.php';
        }
        $settings = media_get_image_settings();
        $sizes = $settings['sizes'] ?? [
            'thumb' => ['width' => 150, 'height' => 150, 'crop' => true],
            'small' => ['width' => 300, 'height' => 300, 'crop' => false],
            'medium' => ['width' => 768, 'height' => 0, 'crop' => false],
            'large' => ['width' => 1200, 'height' => 0, 'crop' => false],
        ];
        $format = $settings['format'] ?? 'original';
        $quality = (int)($settings['quality'] ?? 85);
        
        $extension = pathinfo($baseFilename, PATHINFO_EXTENSION);
        $baseName = pathinfo($baseFilename, PATHINFO_FILENAME);
        
        foreach ($sizes as $name => $cfg) {
            $maxW = (int)($cfg['width'] ?? 0);
            $maxH = (int)($cfg['height'] ?? 0);
            $crop = !empty($cfg['crop']);

            $variantFilename = $baseName . '_' . $name . '.' . $extension;
            $variantPath = $this->uploadDir . $subPath . '/' . $variantFilename;

            if ($this->resizeImage($sourcePath, $variantPath, $maxW, $maxH, $crop, $format, $quality, $cropRect)) {
                $webBase = defined('UPLOADS_WEB_PATH') ? rtrim(UPLOADS_WEB_PATH, '/') : '/public/uploads';
                $variants[$name] = [
                    'filename' => $variantFilename,
                    'path' => $webBase . $subPath . '/' . $variantFilename,
                    'width' => $maxW,
                    'height' => $maxH
                ];
            }
        }
        
        return $variants;
    }
    
    private function resizeImage($source, $destination, $maxWidth, $maxHeight, $crop = false, $targetFormat = 'original', $quality = 85, $cropRect = null) {
        $imageInfo = getimagesize($source);
        if (!$imageInfo) {
            return false;
        }

        $origWidth = $imageInfo[0];
        $origHeight = $imageInfo[1];
        $mimeType = $imageInfo['mime'];

        // Source region to read from. A global crop rect (percentages 0-100,
        // stored on the media item) narrows the source so every preset re-crops.
        $srcX = 0; $srcY = 0;
        $sourceWidth = $origWidth; $sourceHeight = $origHeight;
        if (is_array($cropRect) && isset($cropRect['w'], $cropRect['h']) && $cropRect['w'] > 0 && $cropRect['h'] > 0) {
            $srcX = (int)round(max(0, (float)($cropRect['x'] ?? 0)) / 100 * $origWidth);
            $srcY = (int)round(max(0, (float)($cropRect['y'] ?? 0)) / 100 * $origHeight);
            $sourceWidth = max(1, (int)round((float)$cropRect['w'] / 100 * $origWidth));
            $sourceHeight = max(1, (int)round((float)$cropRect['h'] / 100 * $origHeight));
            if ($srcX + $sourceWidth > $origWidth) $sourceWidth = $origWidth - $srcX;
            if ($srcY + $sourceHeight > $origHeight) $sourceHeight = $origHeight - $srcY;
        }

        if ($maxWidth <= 0 && $maxHeight <= 0) {
            $maxWidth = $sourceWidth;
            $maxHeight = $sourceHeight;
        } elseif ($maxWidth <= 0) {
            $maxWidth = (int)round($sourceWidth * ($maxHeight / $sourceHeight));
        } elseif ($maxHeight <= 0) {
            $maxHeight = (int)round($sourceHeight * ($maxWidth / $sourceWidth));
        }

        // Calculate new dimensions
        if ($crop) {
            $targetRatio = $maxWidth / $maxHeight;
            $sourceRatio = $sourceWidth / $sourceHeight;
            if ($sourceRatio > $targetRatio) {
                // Source is wider
                $newHeight = $maxHeight;
                $newWidth = (int)round($maxHeight * $sourceRatio);
            } else {
                $newWidth = $maxWidth;
                $newHeight = (int)round($maxWidth / $sourceRatio);
            }
        } else {
            $ratio = min($maxWidth / $sourceWidth, $maxHeight / $sourceHeight);
            $newWidth = (int)($sourceWidth * $ratio);
            $newHeight = (int)($sourceHeight * $ratio);
        }

        // Create image resource
        switch ($mimeType) {
            case 'image/jpeg':
                $sourceImage = imagecreatefromjpeg($source);
                break;
            case 'image/png':
                $sourceImage = imagecreatefrompng($source);
                break;
            case 'image/gif':
                $sourceImage = imagecreatefromgif($source);
                break;
            case 'image/webp':
                $sourceImage = imagecreatefromwebp($source);
                break;
            default:
                return false;
        }
        
        if (!$sourceImage) {
            return false;
        }
        
        // Create resized image
        $destinationImage = imagecreatetruecolor($newWidth, $newHeight);
        
        // Preserve transparency for PNG/GIF
        if ($mimeType === 'image/png' || $mimeType === 'image/gif') {
            imagealphablending($destinationImage, false);
            imagesavealpha($destinationImage, true);
            $transparent = imagecolorallocatealpha($destinationImage, 255, 255, 255, 127);
            imagefilledrectangle($destinationImage, 0, 0, $newWidth, $newHeight, $transparent);
        }
        
        imagecopyresampled($destinationImage, $sourceImage, 0, 0, $srcX, $srcY, $newWidth, $newHeight, $sourceWidth, $sourceHeight);
        
        // Save resized image
        $result = false;
        $fmt = $targetFormat === 'original' ? $mimeType : ('image/' . $targetFormat);
        if ($fmt === 'image/jpeg' || $fmt === 'image/jpg') {
            $result = imagejpeg($destinationImage, $destination, $quality);
        } elseif ($fmt === 'image/png') {
            // For PNG, invert quality: 0 (no compression) - 9 (max). Map 10-100 to 0-9.
            $pngQuality = (int)round((100 - max(10, min(100, $quality))) / 10);
            $result = imagepng($destinationImage, $destination, $pngQuality);
        } elseif ($fmt === 'image/gif') {
            $result = imagegif($destinationImage, $destination);
        } elseif ($fmt === 'image/webp') {
            $result = imagewebp($destinationImage, $destination, $quality);
        }
        
        imagedestroy($sourceImage);
        imagedestroy($destinationImage);
        
        return $result;
    }
    
    /** Map a stored web path (.../uploads/2026/06/file.png) to the physical file under uploadDir.
     *  Handles both the year/month layout and legacy flat files. */
    private function physicalPath($webPath): ?string {
        $p = (string) $webPath;
        if ($p === '') return null;
        $pos = strrpos($p, '/uploads/');
        $rel = $pos !== false ? substr($p, $pos + strlen('/uploads/')) : basename($p);
        $rel = ltrim(str_replace('..', '', $rel), '/');   // keep it inside uploadDir
        return $rel !== '' ? $this->uploadDir . '/' . $rel : null;
    }

    /** POST /media/{id}/restore: bring a trashed item back (its files were kept). */
    public function restore($id) {
        $id = (int) $id;
        $stmt = $this->db->prepare("UPDATE media SET deleted_at = NULL, updated_at = NOW() WHERE id = ? AND deleted_at IS NOT NULL");
        $stmt->execute([$id]);
        if ($stmt->rowCount() === 0) {
            return ['error' => 'Media not found in the trash', 'code' => 404];
        }
        return $this->show($id);
    }

    public function delete($id) {
        $id = (int) $id;
        // An API client (or ?trash=1) only moves the item to the trash: files stay, restore brings it back.
        // The admin screen keeps its hard delete.
        if (!empty($GLOBALS['current_user']['api_token_id']) || !empty($_GET['trash'])) {
            $soft = $this->db->prepare("UPDATE media SET deleted_at = NOW(), updated_at = NOW() WHERE id = ? AND deleted_at IS NULL");
            $soft->execute([$id]);
            if ($soft->rowCount() === 0) {
                return ['error' => 'Media not found', 'code' => 404];
            }
            return ['message' => 'Media moved to the trash', 'hard_deleted' => false];
        }
        $stmt = $this->db->prepare("SELECT file_path, variants FROM media WHERE id = ? AND deleted_at IS NULL LIMIT 1");
        $stmt->execute([$id]);
        $media = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$media) {
            return ['error' => 'Media not found', 'code' => 404];
        }

        $paths = [];
        if (!empty($media['file_path'])) {
            $paths[] = $media['file_path'];
        }
        $variants = $media['variants'];
        if (is_string($variants)) {
            $variants = json_decode($variants, true);
        }
        if (is_array($variants)) {
            foreach ($variants as $v) {
                if (is_array($v) && !empty($v['path'])) {
                    $paths[] = $v['path'];
                }
            }
        }
        foreach ($paths as $webPath) {
            $abs = $this->physicalPath($webPath);
            if ($abs && is_file($abs)) {
                @unlink($abs);
            }
        }

        try {
            $del = $this->db->prepare("DELETE FROM media WHERE id = ?");
            $del->execute([$id]);
        } catch (\PDOException $e) {
            error_log('media hard delete failed: ' . $e->getMessage());
            $soft = $this->db->prepare("UPDATE media SET deleted_at = NOW(), updated_at = NOW() WHERE id = ?");
            $soft->execute([$id]);
            return ['message' => 'Media deleted', 'hard_deleted' => false];
        }

        return ['message' => 'Media deleted', 'hard_deleted' => true];
    }
}


