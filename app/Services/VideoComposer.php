<?php

namespace App\Services;

use RuntimeException;

/**
 * Montage vidéo côté serveur (ffmpeg) : même logique que l'éditeur de l'application.
 * Chaque clip est coupé / recadré / filtré / normalisé en 720x1280, puis les clips sont
 * mis bout à bout, puis (option) une musique est ajoutée.
 *
 * Sécurité : aucune chaîne venant du client n'est envoyée telle quelle à ffmpeg.
 * Les réglages de filtre sont des nombres bornés, les commandes sont passées en tableau
 * (pas de shell), les chemins sont créés par le serveur.
 */
class VideoComposer
{
    private const WIDTH = 720;
    private const HEIGHT = 1280;

    private string $ffmpeg;
    private string $ffprobe;
    private string $vcodec;

    public function __construct(?string $ffmpeg = null, ?string $ffprobe = null, ?string $vcodec = null)
    {
        $this->ffmpeg = $ffmpeg ?: (function_exists('env') ? env('FFMPEG_PATH', 'ffmpeg') : 'ffmpeg');
        $this->ffprobe = $ffprobe ?: (function_exists('env') ? env('FFPROBE_PATH', 'ffprobe') : 'ffprobe');
        $this->vcodec = $vcodec ?: (function_exists('env') ? env('FFMPEG_VCODEC', 'libx264') : 'libx264');
    }

    /** Vérifie que ffmpeg est utilisable (sert à un message d'erreur clair). */
    public function isAvailable(): bool
    {
        try {
            [$code] = $this->run([$this->ffmpeg, '-version']);
            return $code === 0;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * @param array<int,array{path:string,is_image:bool,start_ms:float,end_ms:float}> $clips
     * @param array{mute?:bool,filter?:array,crop_fill?:bool,zoom?:float,pan_x?:float,pan_y?:float} $options
     */
    public function compose(array $clips, array $options, ?string $musicPath, string $outputPath): void
    {
        if (!$clips) {
            throw new RuntimeException('Aucun clip.');
        }

        $originalVolume = $this->volume($options['original_volume'] ?? 1);
        $musicVolume = $this->volume($options['music_volume'] ?? 1);
        $mute = (bool) ($options['mute'] ?? false) || $originalVolume <= 0.0;
        $vf = $this->videoFilter($options);
        $audioFormat = 'aresample=44100,aformat=sample_fmts=fltp:channel_layouts=stereo';
        // Sans musique, le volume du son d'origine s'applique directement ; avec musique, il est réglé au mixage
        if ($musicPath === null && $originalVolume < 1.0) {
            $audioFormat .= ',volume=' . number_format($originalVolume, 3, '.', '');
        }
        // Effet de voix : appliqué au son d'origine seulement, pas à la musique
        $voices = [
            'baby' => 'asetrate=61740,aresample=44100,atempo=0.714286',
            'deep' => 'asetrate=33075,aresample=44100,atempo=1.333333',
            'robot' => "afftfilt=real='hypot(re,im)*sin(0)':imag='hypot(re,im)*cos(0)':win_size=512:overlap=0.75",
            'echo' => 'aecho=0.8:0.85:120:0.4',
        ];
        if (isset($voices[$options['voice'] ?? ''])) {
            $audioFormat .= ',' . $voices[$options['voice']];
        }
        $silence = 'anullsrc=r=44100:cl=stereo';

        $tmpDir = dirname($outputPath);
        $stamp = bin2hex(random_bytes(6));
        $segments = [];
        $temporary = [];

        try {
            foreach ($clips as $i => $clip) {
                $seconds = max(0.3, ($clip['end_ms'] - $clip['start_ms']) / 1000);
                $secondsText = number_format($seconds, 3, '.', '');
                // Vitesse (0,3x à 3x) : la durée de sortie change, pas celle lue dans le fichier
                $speed = $clip['is_image'] ? 1.0 : max(0.3, min(3.0, (float) ($clip['speed'] ?? 1)));
                $outText = number_format($seconds / $speed, 3, '.', '');
                $vSpeed = $speed == 1.0 ? '' : 'setpts=PTS/' . number_format($speed, 4, '.', '') . ',';
                $aSpeed = $speed == 1.0 ? '' : ',' . $this->atempoChain($speed);
                $segment = "{$tmpDir}/seg_{$stamp}_{$i}.mp4";
                $temporary[] = $segment;

                $args = [$this->ffmpeg, '-y', '-hide_banner', '-loglevel', 'error'];
                if ($clip['is_image']) {
                    array_push($args, '-loop', '1', '-t', $secondsText, '-i', $clip['path']);
                    $graph = "[0:v]{$vf}[v];{$silence},atrim=duration={$secondsText}[a]";
                } else {
                    $start = number_format(max(0, $clip['start_ms']) / 1000, 3, '.', '');
                    array_push($args, '-ss', $start, '-t', $secondsText, '-i', $clip['path']);
                    $useOriginal = !$mute && $this->hasAudio($clip['path']);
                    $graph = $useOriginal
                        ? "[0:v:0]{$vSpeed}{$vf}[v];[0:a:0]{$audioFormat}{$aSpeed}[a]"
                        : "[0:v:0]{$vSpeed}{$vf}[v];{$silence},atrim=duration={$outText}[a]";
                }
                array_push(
                    $args,
                    '-filter_complex', $graph,
                    '-map', '[v]', '-map', '[a]',
                    '-t', $outText,
                    '-c:v', $this->vcodec, '-preset', 'veryfast', '-crf', '26', '-pix_fmt', 'yuv420p',
                    '-c:a', 'aac', '-b:a', '128k', '-ar', '44100', '-ac', '2',
                    '-movflags', '+faststart',
                    $segment
                );
                $this->mustRun($args, $segment);
                $segments[] = $segment;
            }

            if (count($segments) === 1) {
                $merged = $segments[0];
                array_pop($temporary);
            } else {
                $listPath = "{$tmpDir}/list_{$stamp}.txt";
                $temporary[] = $listPath;
                $lines = '';
                foreach ($segments as $seg) {
                    $lines .= "file '" . str_replace("'", "'\\''", $seg) . "'\n";
                }
                file_put_contents($listPath, $lines);
                $merged = "{$tmpDir}/merged_{$stamp}.mp4";
                $temporary[] = $merged;
                $this->mustRun([
                    $this->ffmpeg, '-y', '-hide_banner', '-loglevel', 'error',
                    '-f', 'concat', '-safe', '0', '-i', $listPath,
                    '-c', 'copy', '-movflags', '+faststart', $merged,
                ], $merged);
            }

            if ($musicPath === null) {
                rename($merged, $outputPath);
                $temporary = array_diff($temporary, [$merged]);
                return;
            }

            $mv = number_format($musicVolume, 3, '.', '');
            if ($mute) {
                // Seule la musique est audible
                $graph = "[1:a]aresample=44100,volume={$mv}[a]";
            } else {
                $ov = number_format($originalVolume, 3, '.', '');
                $graph = "[0:a]volume={$ov}[a0];[1:a]aresample=44100,volume={$mv}[a1];"
                    . "[a0][a1]amix=inputs=2:duration=first:dropout_transition=0:normalize=0,alimiter=limit=0.95[a]";
            }
            $this->mustRun([
                $this->ffmpeg, '-y', '-hide_banner', '-loglevel', 'error',
                '-i', $merged,
                // Début du passage de la chanson choisi dans l'éditeur
                '-stream_loop', '-1', '-ss', number_format(max(0, (float) ($options['music_start_ms'] ?? 0)) / 1000, 3, '.', ''), '-i', $musicPath,
                '-filter_complex', $graph,
                '-map', '0:v:0', '-map', '[a]',
                '-c:v', 'copy', '-c:a', 'aac', '-b:a', '160k',
                '-shortest', '-movflags', '+faststart', $outputPath,
            ], $outputPath);
        } finally {
            foreach ($temporary as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
        }
    }

    /** atempo n'accepte que 0,5 à 2 : on enchaîne plusieurs filtres pour 0,3x et 3x. */
    private function atempoChain(float $speed): string
    {
        $parts = [];
        while ($speed > 2.0) {
            $parts[] = 'atempo=2.0';
            $speed /= 2.0;
        }
        while ($speed < 0.5) {
            $parts[] = 'atempo=0.5';
            $speed /= 0.5;
        }
        $parts[] = 'atempo=' . number_format($speed, 4, '.', '');
        return implode(',', $parts);
    }

    /** Chaîne de filtres vidéo (recadrage + look), construite uniquement à partir de nombres bornés. */
    public function videoFilter(array $options): string
    {
        $w = self::WIDTH;
        $h = self::HEIGHT;
        $parts = [];

        if (!empty($options['crop_fill'])) {
            $z = $this->num($options['zoom'] ?? 1, 1, 4);
            $px = $this->num($options['pan_x'] ?? 0, -1, 1);
            $py = $this->num($options['pan_y'] ?? 0, -1, 1);
            $parts[] = "scale={$w}:{$h}:force_original_aspect_ratio=increase";
            $parts[] = "scale=trunc(iw*{$z}/2)*2:trunc(ih*{$z}/2)*2";
            $parts[] = "crop={$w}:{$h}:(iw-{$w})/2*(1+({$px})):(ih-{$h})/2*(1+({$py}))";
        } else {
            $parts[] = "scale={$w}:{$h}:force_original_aspect_ratio=decrease";
            $parts[] = "pad={$w}:{$h}:(ow-iw)/2:(oh-ih)/2";
        }
        $parts[] = 'setsar=1';

        $look = $this->lookFilter($options['filter'] ?? []);
        if ($look !== null) {
            $parts[] = $look;
        }
        $extra = $this->lookExtras($options['look'] ?? []);
        if ($extra !== null) {
            $parts[] = $extra;
        }
        $parts[] = 'fps=30';
        $parts[] = 'format=yuv420p';

        return implode(',', $parts);
    }

    /** Équivalent exact de `ReemFilter.ffmpeg` (Dart). */
    public function lookFilter(array $f): ?string
    {
        $sat = $this->num($f['sat'] ?? 1, 0, 3);
        $contrast = $this->num($f['contrast'] ?? 1, 0.2, 3);
        $brightness = $this->num($f['brightness'] ?? 0, -1, 1);
        $r = $this->num($f['r'] ?? 1, 0, 2);
        $g = $this->num($f['g'] ?? 1, 0, 2);
        $b = $this->num($f['b'] ?? 1, 0, 2);
        $fade = $this->num($f['fade'] ?? 0, 0, 0.5);
        $sepia = !empty($f['sepia']);
        $vignette = !empty($f['vignette']);
        $grain = (int) max(0, min(60, (float) ($f['grain'] ?? 0)));

        $parts = [];
        if ($sepia) {
            $m = (float) $this->num($f['sepia_mix'] ?? 1, 0, 1);
            $l = fn ($id, $sp) => number_format($id + ($sp - $id) * $m, 3, '.', '');
            $parts[] = 'colorchannelmixer=' . $l(1, .393) . ':' . $l(0, .769) . ':' . $l(0, .189) . ':0:' . $l(0, .349) . ':' . $l(1, .686) . ':' . $l(0, .168) . ':0:' . $l(0, .272) . ':' . $l(0, .534) . ':' . $l(1, .131) . ':0';
        }
        if (!$sepia && ($sat != 1 || $contrast != 1 || $brightness != 0)) {
            $parts[] = "eq=contrast={$contrast}:brightness={$brightness}:saturation={$sat}";
        } elseif ($sepia && ($contrast != 1 || $brightness != 0)) {
            $parts[] = "eq=contrast={$contrast}:brightness={$brightness}";
        }
        if ($r != 1 || $g != 1 || $b != 1) {
            $parts[] = "colorchannelmixer=rr={$r}:gg={$g}:bb={$b}";
        }
        if ($fade > 0) {
            $parts[] = "curves=all='0/{$fade} 1/1'";
        }
        if ($vignette) {
            $parts[] = 'vignette=PI/5';
        }
        if ($grain > 0) {
            $parts[] = "noise=alls={$grain}:allf=t";
        }

        return $parts ? implode(',', $parts) : null;
    }

    /**
     * Intensité, effets et réglages (équivalent de `ReemLook.ffmpeg`, partie hors filtre de base).
     * Uniquement des nombres bornés envoyés par l'application ; aucun texte libre n'arrive dans la commande.
     */
    public function lookExtras(array $l): ?string
    {
        if (!$l) {
            return null;
        }
        $n = fn ($k, $min, $max) => (float) $this->num($l[$k] ?? 0, $min, $max);
        $parts = [];

        // Réglages (mêmes formules que ReemAdjust.asFilter)
        $adj = $this->lookFilter([
            'sat' => 1 + $n('adj_saturation', -1, 1),
            'contrast' => 1 + $n('adj_contrast', -1, 1) * 0.5,
            'brightness' => $n('adj_brightness', -1, 1) * 0.2 + $n('adj_exposure', -1, 1) * 0.25,
            'r' => 1 + $n('adj_temperature', -1, 1) * 0.12,
            'b' => 1 - $n('adj_temperature', -1, 1) * 0.12,
        ]);
        if ($adj !== null) {
            $parts[] = $adj;
        }

        // Lumière chaude / froide
        $w = $n('light_warm', 0, 1);
        $c = $n('light_cool', 0, 1);
        if ($w > 0 || $c > 0) {
            $light = $this->lookFilter([
                'r' => 1 + 0.12 * $w - 0.08 * $c,
                'g' => 1 + 0.02 * $w,
                'b' => 1 - 0.1 * $w + 0.12 * $c,
                'brightness' => 0.03 * max($w, $c),
            ]);
            if ($light !== null) {
                $parts[] = $light;
            }
        }

        // Zoom fixe (jusqu'à x1,3)
        $zoom = $n('zoom', 0, 1);
        if ($zoom > 0.02) {
            $z = number_format(1 + 0.3 * $zoom, 3, '.', '');
            $parts[] = "scale=trunc(iw*{$z}/2)*2:trunc(ih*{$z}/2)*2,crop=trunc(iw/{$z}/2)*2:trunc(ih/{$z}/2)*2";
        }
        // Flou doux et adoucissement
        $soften = max(0, min(1.5, $n('blur', 0, 1) * 0.9 + $n('soften', 0, 1) * 0.5));
        if ($soften > 0.02) {
            $parts[] = 'unsharp=13:13:-' . number_format($soften, 2, '.', '') . ':13:13:0';
        }
        $clarity = $n('clarity', 0, 1);
        if ($clarity > 0.02) {
            $parts[] = 'unsharp=5:5:' . number_format(0.3 + $clarity * 1.2, 2, '.', '') . ':5:5:0';
        }
        $v = $n('vignette', 0, 1);
        if ($v >= 0.12) {
            $parts[] = 'vignette=PI/' . number_format(2 + 3 * $v, 2, '.', '');
        }
        $g = (int) round($n('grain', 0, 1) * 20);
        if ($g > 0) {
            $parts[] = "noise=alls={$g}:allf=t";
        }

        return $parts ? implode(',', $parts) : null;
    }

    /** Nombre borné, écrit avec 3 décimales (jamais de texte libre dans la commande). */
    private function num($value, float $min, float $max): string
    {
        $v = is_numeric($value) ? (float) $value : 0.0;
        $v = max($min, min($max, $v));
        return number_format($v, 3, '.', '');
    }

    /** Volume entre 0 et 1. */
    private function volume($value): float
    {
        $v = is_numeric($value) ? (float) $value : 1.0;
        return max(0.0, min(1.0, $v));
    }

    private function hasAudio(string $path): bool
    {
        try {
            [$code, $out] = $this->run([
                $this->ffprobe, '-v', 'error', '-select_streams', 'a',
                '-show_entries', 'stream=index', '-of', 'csv=p=0', $path,
            ]);
            return $code === 0 && trim($out) !== '';
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Accepte une source musicale audio ou une vidéo qui contient une piste audio. */
    public function sourceHasAudio(string $path): bool
    {
        return $this->hasAudio($path);
    }

    private function mustRun(array $args, string $expectedOutput): void
    {
        [$code, , $err] = $this->run($args);
        if ($code !== 0 || !is_file($expectedOutput) || filesize($expectedOutput) === 0) {
            throw new RuntimeException('ffmpeg a échoué : ' . mb_substr(trim($err), -400));
        }
    }

    /** @return array{0:int,1:string,2:string} code, sortie, erreurs */
    private function run(array $args): array
    {
        $process = proc_open($args, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Impossible de lancer ffmpeg.');
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = '';
        $err = '';
        while (true) {
            $status = proc_get_status($process);
            $out .= stream_get_contents($pipes[1]);
            $err .= stream_get_contents($pipes[2]);
            if (!$status['running']) {
                break;
            }
            usleep(20000);
        }
        $out .= stream_get_contents($pipes[1]);
        $err .= stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        // proc_close renvoie -1 si le statut a déjà été lu : on reprend celui de proc_get_status
        if ($code === -1 && isset($status['exitcode']) && $status['exitcode'] >= 0) {
            $code = $status['exitcode'];
        }
        return [$code, $out, $err];
    }
}
