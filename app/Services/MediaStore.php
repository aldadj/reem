<?php

namespace App\Services;

use GuzzleHttp\Client;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * Stockage des médias (vidéos, photos, sons) sur un stockage compatible S3 (Backblaze B2, Cloudflare R2…).
 * Si les variables B2_* ne sont pas définies, enabled() renvoie false et chaque contrôleur
 * continue d'utiliser Cloudinary comme avant.
 *
 * Variables d'environnement (Render) :
 *   B2_ENDPOINT    ex. s3.eu-central-003.backblazeb2.com   (sans https://)
 *   B2_KEY_ID      keyID de la clé d'application
 *   B2_APP_KEY     applicationKey (secret)
 *   B2_BUCKET      nom du bucket public
 *   B2_PUBLIC_URL  ex. https://f003.backblazeb2.com/file/reem-media   (sans « / » final)
 */
class MediaStore
{
    private static function cfg(string $name): string
    {
        return trim((string) env($name, ''), " \t\n\r\0\x0B\"'");
    }

    public static function enabled(): bool
    {
        return self::cfg('B2_ENDPOINT') !== '' && self::cfg('B2_KEY_ID') !== ''
            && self::cfg('B2_APP_KEY') !== '' && self::cfg('B2_BUCKET') !== '' && self::cfg('B2_PUBLIC_URL') !== '';
    }

    private static function mimeFor(string $ext): string
    {
        return match (strtolower($ext)) {
            'mp4' => 'video/mp4',
            'mov' => 'video/quicktime',
            'webm' => 'video/webm',
            'mkv' => 'video/x-matroska',
            'avi' => 'video/x-msvideo',
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            'heic' => 'image/heic',
            'heif' => 'image/heif',
            'gif' => 'image/gif',
            'wav' => 'audio/wav',
            'ogg' => 'audio/ogg',
            'm4a' => 'audio/mp4',
            default => 'application/octet-stream',
        };
    }


    /** Clé d'envoi directe depuis l'application : dossier, utilisateur, mois, hasard. */
    public static function newKey(string $folder, int $userId, string $ext): string
    {
        $ext = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $ext)) ?: 'bin';

        return trim($folder, '/') . '/' . $userId . '/' . date('Ym') . '-' . Str::lower(Str::random(24)) . '.' . $ext;
    }

    public static function publicUrl(string $key): string
    {
        return self::cfg('B2_PUBLIC_URL') . '/' . $key;
    }

    public static function mime(string $ext): string
    {
        return self::mimeFor($ext);
    }

    /** Le fichier existe-t-il bien chez le stockage ? */
    public static function exists(string $key): bool
    {
        try {
            self::request('HEAD', $key, null, null);

            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Adresse signée (AWS Signature V4 dans l'URL) : l'application envoie le fichier directement
     * au stockage avec un PUT, sans passer par le serveur (gratuit et petit).
     */
    public static function presignPut(string $key, int $expires = 3600): string
    {
        $host = preg_replace('#^https?://#', '', rtrim(self::cfg('B2_ENDPOINT'), '/'));
        $region = preg_match('/^s3\.([a-z0-9\-]+)\./', $host, $m) ? $m[1] : (str_contains($host, 'r2.cloudflarestorage.com') ? 'auto' : 'us-west-004');
        $bucket = self::cfg('B2_BUCKET');
        $keyId = self::cfg('B2_KEY_ID');
        $secret = self::cfg('B2_APP_KEY');

        $amzDate = gmdate('Ymd\THis\Z');
        $day = gmdate('Ymd');
        $scope = $day . '/' . $region . '/s3/aws4_request';
        $uri = '/' . $bucket . '/' . implode('/', array_map('rawurlencode', explode('/', $key)));

        $query = [
            'X-Amz-Algorithm' => 'AWS4-HMAC-SHA256',
            'X-Amz-Credential' => $keyId . '/' . $scope,
            'X-Amz-Date' => $amzDate,
            'X-Amz-Expires' => (string) $expires,
            'X-Amz-SignedHeaders' => 'host',
        ];
        ksort($query);
        $pairs = [];
        foreach ($query as $k => $v) {
            $pairs[] = rawurlencode($k) . '=' . rawurlencode($v);
        }
        $canonicalQuery = implode('&', $pairs);

        $canonical = "PUT\n" . $uri . "\n" . $canonicalQuery . "\nhost:" . $host . "\n\nhost\nUNSIGNED-PAYLOAD";
        $toSign = "AWS4-HMAC-SHA256\n" . $amzDate . "\n" . $scope . "\n" . hash('sha256', $canonical);
        $kDate = hash_hmac('sha256', $day, 'AWS4' . $secret, true);
        $kRegion = hash_hmac('sha256', $region, $kDate, true);
        $kService = hash_hmac('sha256', 's3', $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $toSign, $kSigning);

        return 'https://' . $host . $uri . '?' . $canonicalQuery . '&X-Amz-Signature=' . $signature;
    }

    /**
     * Envoie un fichier. Renvoie ['secure_url' => adresse publique, 'public_id' => clé].
     */
    public static function upload(string $localPath, string $folder, string $ext): array
    {
        $ext = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $ext)) ?: 'bin';
        $key = trim($folder, '/') . '/' . date('Ym') . '-' . Str::lower(Str::random(24)) . '.' . $ext;
        self::request('PUT', $key, $localPath, self::mimeFor($ext));

        return ['secure_url' => self::cfg('B2_PUBLIC_URL') . '/' . $key, 'public_id' => $key];
    }

    public static function delete(string $key): void
    {
        try {
            self::request('DELETE', $key, null, null);
        } catch (\Throwable $e) {
            Log::warning('Suppression du média impossible : ' . $e->getMessage());
        }
    }

    /**
     * Rend la vidéo lisible partout : si elle n'est pas en H.264 (8 bits), par exemple HEVC / H.265
     * (téléphones Android récents) ou VP9, elle est convertie puis remplace le fichier au même endroit
     * (même adresse, rien à changer dans la base). Les vidéos déjà en H.264 ne sont pas touchées.
     * Réglage léger pour le serveur gratuit : 720p maximum, un seul thread.
     * À lancer après l'envoi de la réponse (la publication n'attend pas).
     */
    public static function normalizeToH264(string $key): bool
    {
        if (!self::enabled()) {
            return false;
        }
        @set_time_limit(0);
        @ignore_user_abort(true);
        $url = self::publicUrl($key);
        $in = null;
        $out = null;
        try {
            [$code, $json] = self::run([self::ffprobe(), '-v', 'error', '-select_streams', 'v:0', '-show_entries', 'stream=codec_name,pix_fmt,width,height:format=bit_rate', '-of', 'json', $url], 90);
            if ($code !== 0) {
                Log::warning('Conversion vidéo : lecture du format impossible pour ' . $key);

                return false;
            }
            $info = json_decode($json, true);
            $stream = $info['streams'][0] ?? null;
            if (!$stream) {
                return false;
            }
            $codec = (string) ($stream['codec_name'] ?? '');
            $pix = (string) ($stream['pix_fmt'] ?? '');
            $compatible = $codec === 'h264' && $pix === 'yuv420p';
            // Trop lourde pour un petit forfait : plus de 720p, ou plus de 2,2 Mbit/s
            $heavy = min((int) ($stream['width'] ?? 0), (int) ($stream['height'] ?? 0)) > 720
                || (int) ($info['format']['bit_rate'] ?? 0) > 2200000;
            if ($compatible && !$heavy) {
                return false; // déjà compatible et légère
            }

            $in = tempnam(sys_get_temp_dir(), 'reemsrc_');
            $res = (new Client())->request('GET', $url, ['sink' => $in, 'timeout' => 300, 'connect_timeout' => 20, 'http_errors' => false]);
            if ($res->getStatusCode() !== 200 || !is_file($in) || filesize($in) === 0) {
                return false;
            }
            $out = tempnam(sys_get_temp_dir(), 'reemh264_') . '.mp4';
            [$c, , $err] = self::run([
                self::ffmpeg(), '-nostdin', '-threads', '1', '-y', '-hide_banner', '-loglevel', 'error',
                '-i', $in,
                '-map', '0:v:0', '-map', '0:a:0?',
                // 720 px sur le petit côté (les vidéos verticales restent nettes)
                '-vf', 'scale=if(gt(iw\\,ih)\\,-2\\,min(720\\,iw)):if(gt(iw\\,ih)\\,min(720\\,ih)\\,-2),format=yuv420p',
                '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '27', '-maxrate', '1800k', '-bufsize', '3600k', '-profile:v', 'main',
                '-x264-params', 'rc-lookahead=8:ref=2',
                '-c:a', 'aac', '-b:a', '128k',
                '-movflags', '+faststart',
                $out,
            ], 1500);
            if ($c !== 0 || !is_file($out) || filesize($out) === 0) {
                Log::warning('Conversion vidéo H.264 échouée pour ' . $key . ' : ' . mb_substr((string) $err, 0, 300));

                return false;
            }
            // Une vidéo déjà lisible n'est remplacée que si le résultat est vraiment plus léger
            if ($compatible && filesize($out) > filesize($in) * 0.85) {
                return false;
            }
            self::request('PUT', $key, $out, 'video/mp4');
            Log::info('Conversion vidéo : ' . $key . ' converti (' . $codec . '/' . $pix . ' -> h264).');

            return true;
        } catch (\Throwable $e) {
            Log::warning('Conversion vidéo impossible pour ' . $key . ' : ' . $e->getMessage());

            return false;
        } finally {
            foreach ([$in, $out] as $f) {
                if ($f && is_file($f)) {
                    @unlink($f);
                }
            }
        }
    }

    /** Requête S3 signée (AWS Signature V4), sans bibliothèque supplémentaire. */
    private static function request(string $method, string $key, ?string $file, ?string $contentType): void
    {
        $host = self::cfg('B2_ENDPOINT');
        $host = preg_replace('#^https?://#', '', rtrim($host, '/'));
        $region = preg_match('/^s3\.([a-z0-9\-]+)\./', $host, $m) ? $m[1] : (str_contains($host, 'r2.cloudflarestorage.com') ? 'auto' : 'us-west-004');
        $bucket = self::cfg('B2_BUCKET');
        $keyId = self::cfg('B2_KEY_ID');
        $secret = self::cfg('B2_APP_KEY');

        $amzDate = gmdate('Ymd\THis\Z');
        $day = gmdate('Ymd');
        $uri = '/' . $bucket . '/' . implode('/', array_map('rawurlencode', explode('/', $key)));
        $payloadHash = $file !== null ? hash_file('sha256', $file) : hash('sha256', '');

        $headers = ['host' => $host, 'x-amz-content-sha256' => $payloadHash, 'x-amz-date' => $amzDate];
        if ($contentType) {
            $headers['content-type'] = $contentType;
        }
        ksort($headers);
        $canonicalHeaders = '';
        foreach ($headers as $k => $v) {
            $canonicalHeaders .= $k . ':' . trim($v) . "\n";
        }
        $signed = implode(';', array_keys($headers));
        $canonical = $method . "\n" . $uri . "\n\n" . $canonicalHeaders . "\n" . $signed . "\n" . $payloadHash;
        $scope = $day . '/' . $region . '/s3/aws4_request';
        $toSign = "AWS4-HMAC-SHA256\n" . $amzDate . "\n" . $scope . "\n" . hash('sha256', $canonical);
        $kDate = hash_hmac('sha256', $day, 'AWS4' . $secret, true);
        $kRegion = hash_hmac('sha256', $region, $kDate, true);
        $kService = hash_hmac('sha256', 's3', $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $toSign, $kSigning);

        $send = $headers;
        unset($send['host']);
        $send['Authorization'] = 'AWS4-HMAC-SHA256 Credential=' . $keyId . '/' . $scope . ', SignedHeaders=' . $signed . ', Signature=' . $signature;

        $options = ['headers' => $send, 'http_errors' => false, 'timeout' => 600, 'connect_timeout' => 20];
        $handle = null;
        if ($file !== null) {
            $handle = fopen($file, 'rb');
            $options['body'] = $handle;
        }
        try {
            $res = (new Client())->request($method, 'https://' . $host . $uri, $options);
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }
        $status = $res->getStatusCode();
        if ($status < 200 || $status >= 300) {
            Log::error('Stockage B2 : ' . $method . ' ' . $status . ' ' . mb_substr((string) $res->getBody(), 0, 300));
            throw new \RuntimeException('Envoi du fichier impossible (stockage ' . $status . ').');
        }
    }

    // ---------------------------------------------------------------------------------------------
    // ffmpeg : découpe, filtre, miniature, durée (le stockage ne transforme rien tout seul)
    // ---------------------------------------------------------------------------------------------

    private static function run(array $cmd, int $timeout = 600): array
    {
        try {
            $p = new Process($cmd);
            $p->setTimeout($timeout);
            $p->run();

            return [$p->getExitCode(), $p->getOutput(), $p->getErrorOutput()];
        } catch (\Throwable $e) {
            return [1, '', $e->getMessage()];
        }
    }

    private static function ffmpeg(): string
    {
        return self::cfg('FFMPEG_PATH') ?: 'ffmpeg';
    }

    private static function ffprobe(): string
    {
        return self::cfg('FFPROBE_PATH') ?: 'ffprobe';
    }

    /** Durée en secondes (0 si inconnue). */
    public static function duration(string $path): float
    {
        [$code, $out] = self::run([self::ffprobe(), '-v', 'error', '-show_entries', 'format=duration', '-of', 'default=nw=1:nk=1', $path], 60);

        return $code === 0 ? (float) trim($out) : 0.0;
    }

    /** Miniature JPEG (chemin du fichier temporaire) ou null si ffmpeg est indisponible. */
    public static function thumbnailFile(string $videoPath): ?string
    {
        $out = tempnam(sys_get_temp_dir(), 'reemthumb_') . '.jpg';
        foreach (['0.4', '0'] as $at) {
            [$code] = self::run([self::ffmpeg(), '-nostdin', '-threads', '1', '-y', '-hide_banner', '-loglevel', 'error', '-ss', $at, '-i', $videoPath, '-frames:v', '1', '-vf', 'scale=540:-2', '-q:v', '5', $out], 90);
            if ($code === 0 && is_file($out) && filesize($out) > 0) {
                return $out;
            }
        }
        @unlink($out);

        return null;
    }

    /** Miniature envoyée au stockage ; renvoie son adresse ou null. */
    public static function uploadThumbnailFor(string $videoPath, string $folder): ?string
    {
        $thumb = self::thumbnailFile($videoPath);
        if (!$thumb) {
            return null;
        }
        try {
            return self::upload($thumb, $folder, 'jpg')['secure_url'];
        } catch (\Throwable $e) {
            return null;
        } finally {
            @unlink($thumb);
        }
    }

    private const FILTERS = [
        'gray' => 'hue=s=0',
        'sepia' => 'colorchannelmixer=.393:.769:.189:0:.349:.686:.168:0:.272:.534:.131:0',
        'vintage' => 'colorchannelmixer=.393:.769:.189:0:.349:.686:.168:0:.272:.534:.131:0,vignette',
        'cold' => 'colorbalance=bs=.25:bm=.15:rs=-.1',
        'warm' => 'colorbalance=rs=.25:rm=.15:bs=-.1',
    ];

    /**
     * Vidéo publiée : découpe et filtre éventuels (ffmpeg), envoi, miniature.
     * @param array{trim_start?:float,trim_end?:float,filter?:?string,thumbnail?:?string} $opt
     * @return array{url:string,key:string,thumbnail:?string,duration:float}
     */
    public static function uploadVideo(string $path, string $folder, string $ext, array $opt = []): array
    {
        $source = $path;
        $temp = null;
        $filter = $opt['filter'] ?? null;
        $needTrim = isset($opt['trim_end']) && (float) $opt['trim_end'] > 0;
        // Serveur gratuit (512 Mo) : pas de ré-encodage pour appliquer un filtre. Seule la découpe est faite, sans ré-encodage.
        $needFilter = false;

        if ($needTrim || $needFilter) {
            $temp = tempnam(sys_get_temp_dir(), 'reemvid_') . '.mp4';
            $cmd = [self::ffmpeg(), '-nostdin', '-threads', '1', '-y', '-hide_banner', '-loglevel', 'error'];
            if ($needTrim) {
                $cmd[] = '-ss';
                $cmd[] = (string) round((float) ($opt['trim_start'] ?? 0), 2);
                $cmd[] = '-to';
                $cmd[] = (string) round((float) $opt['trim_end'], 2);
            }
            array_push($cmd, '-i', $path);
            if ($needFilter) {
                array_push($cmd, '-vf', self::FILTERS[$filter]);
            }
            array_push($cmd, '-c', 'copy', '-movflags', '+faststart', $temp);
            [$code, , $err] = self::run($cmd, 900);
            if ($code === 0 && is_file($temp) && filesize($temp) > 0) {
                $source = $temp;
                $ext = 'mp4';
            } else {
                Log::warning('Découpe/filtre ignorés (ffmpeg) : ' . mb_substr($err, -300));
                @unlink($temp);
                $temp = null;
            }
        }

        try {
            $up = self::upload($source, $folder, $ext);
            $thumb = null;
            if (!empty($opt['thumbnail']) && is_file($opt['thumbnail'])) {
                $thumb = self::upload($opt['thumbnail'], 'reem/thumbnails', pathinfo($opt['thumbnail'], PATHINFO_EXTENSION) ?: 'jpg')['secure_url'];
            } else {
                $thumb = self::uploadThumbnailFor($source, 'reem/thumbnails');
            }

            return ['url' => $up['secure_url'], 'key' => $up['public_id'], 'thumbnail' => $thumb, 'duration' => self::duration($source)];
        } finally {
            if ($temp) {
                @unlink($temp);
            }
        }
    }
}
