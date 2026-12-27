<?php

namespace Simp\Pindrop\FileSystem;

use InvalidArgumentException;
use RuntimeException;

/**
 * Image processing through the ffmpeg / ffprobe command line tools.
 *
 * Commands run without a shell (array form of proc_open).
 * Every method that writes a file returns the output path and throws on failure.
 */
class ImageProcessor
{
    protected ?string $ffmpeg;
    protected ?string $ffprobe;
    protected int $timeout;

    /**
     * @param string|null $ffmpeg_dir Directory holding the binaries. Null = search PATH.
     */
    public function __construct(?string $ffmpeg_dir = null, int $timeout = 120)
    {
        $this->ffmpeg = $this->locate('ffmpeg', $ffmpeg_dir);
        $this->ffprobe = $this->locate('ffprobe', $ffmpeg_dir);
        $this->positive(['timeout' => $timeout]);
        $this->timeout = $timeout;
    }

    /* -------------------------------------------------------- Availability */

    /** True if ffmpeg and ffprobe can be run. Use it to hide features in the UI. */
    public function isAvailable(): bool
    {
        try {
            $this->ensureAvailable();
        } catch (RuntimeException) {
            return false;
        }

        return true;
    }

    /** Called before every command, so no action runs without the binaries. */
    protected function ensureAvailable(): void
    {
        if (!function_exists('proc_open')) {
            throw new RuntimeException('proc_open is disabled on this server.');
        }

        clearstatcache();
        foreach (['ffmpeg' => $this->ffmpeg, 'ffprobe' => $this->ffprobe] as $name => $path) {
            if ($path === null || !is_file($path) || !is_executable($path)) {
                throw new RuntimeException("$name is not available.");
            }
        }
    }

    /* ---------------------------------------------------------------- Info */

    /** Raw ffprobe data (format + streams). */
    public function probe(string $input): array
    {
        $out = $this->run([
            $this->ffprobe,
            '-v',
            'error',
            '-show_format',
            '-show_streams',
            '-of',
            'json',
            ...$this->inputArgs($input),
        ])['stdout'];

        return json_decode($out, true, 512, JSON_THROW_ON_ERROR);
    }

    public function info(string $input): array
    {
        $data = $this->probe($input);
        foreach ($data['streams'] ?? [] as $s) {
            if (($s['codec_type'] ?? '') !== 'video') {
                continue;
            }
            return [
                'width' => (int) ($s['width'] ?? 0),
                'height' => (int) ($s['height'] ?? 0),
                'codec' => $s['codec_name'] ?? null,
                'pixel_format' => $s['pix_fmt'] ?? null,
                'frames' => isset($s['nb_frames']) ? (int) $s['nb_frames'] : null,
                'size' => (int) ($data['format']['size'] ?? 0),
                'tags' => ($data['format']['tags'] ?? []) + ($s['tags'] ?? []),
            ];
        }
        throw new RuntimeException("No image stream found in: $input");
    }

    /** True if the file decodes as a still or animated image. */
    public function isImage(string $input): bool
    {
        // Outside the try: a missing binary must not read as "not an image".
        $this->ensureAvailable();

        try {
            $data = $this->probe($input);
            $format = $data['format']['format_name'] ?? '';
        } catch (RuntimeException | \JsonException) {
            return false;
        }

        // AVIF/HEIC share a container with MP4, so check the declared brand, not the file name.
        if (str_starts_with($format, 'mov,')) {
            $brand = trim((string) ($data['format']['tags']['major_brand'] ?? ''));
            if (!in_array($brand, ['avif', 'avis', 'heic', 'heix', 'mif1', 'msf1'], true)) {
                return false;
            }
        } elseif (!preg_match('/(^image2$|_pipe$|^gif$|^apng$)/', $format)) {
            return false;
        }

        // A readable header is not enough: decode one frame.
        try {
            $this->run([
                $this->ffmpeg,
                '-hide_banner',
                '-nostdin',
                '-v',
                'error',
                '-xerror',
                ...$this->inputArgs($input),
                '-frames:v',
                '1',
                '-f',
                'null',
                '-',
            ]);
        } catch (RuntimeException) {
            return false;
        }

        return true;
    }

    /* ---------------------------------------------------- Format and size */

    /** Convert between formats; the output extension picks the format. */
    public function convert(string $input, string $output, ?int $quality = null): string
    {
        return $this->filter($input, $output, '', $quality);
    }

    /** Re-encode at quality 1-100 (PNG is lossless, so only its size changes). */
    public function compress(string $input, string $output, int $quality = 75): string
    {
        return $this->filter($input, $output, '', $quality);
    }

    /** Re-encode without EXIF/GPS and other metadata. */
    public function stripMetadata(string $input, string $output): string
    {
        return $this->filter($input, $output, '');
    }

    /** Resize. Give one side to keep the aspect ratio. */
    public function resize(string $input, string $output, ?int $width = null, ?int $height = null): string
    {
        $this->positive(array_filter(['width' => $width, 'height' => $height], fn($v) => $v !== null));
        if ($width === null && $height === null) {
            throw new InvalidArgumentException('Width or height is required.');
        }
        $w = $width ?? -1;
        $h = $height ?? -1;

        return $this->filter($input, $output, "scale=$w:$h:flags=lanczos");
    }

    /** Fit inside a box without cropping or enlarging. */
    public function fit(string $input, string $output, int $maxW, int $maxH): string
    {
        $this->positive(['max width' => $maxW, 'max height' => $maxH]);
        return $this->filter(
            $input,
            $output,
            "scale='min($maxW,iw)':'min($maxH,ih)':force_original_aspect_ratio=decrease:flags=lanczos"
        );
    }

    /** Fill the box exactly, cropping the overflow from the centre. */
    public function thumbnail(string $input, string $output, int $width, int $height): string
    {
        $this->positive(['width' => $width, 'height' => $height]);
        return $this->filter(
            $input,
            $output,
            "scale=$width:$height:force_original_aspect_ratio=increase:flags=lanczos,crop=$width:$height"
        );
    }

    /** Fit inside an exact canvas and fill the rest with a colour. */
    public function pad(string $input, string $output, int $width, int $height, string $color = 'white'): string
    {
        $this->positive(['width' => $width, 'height' => $height]);
        $c = $this->color($color);

        return $this->filter(
            $input,
            $output,
            "scale=$width:$height:force_original_aspect_ratio=decrease,format=rgba,"
            . "pad=$width:$height:(ow-iw)/2:(oh-ih)/2:color=$c"
        );
    }

    public function border(string $input, string $output, int $size, string $color = 'black'): string
    {
        $this->positive(['size' => $size]);
        $d = $size * 2;
        $c = $this->color($color);

        return $this->filter($input, $output, "format=rgba,pad=iw+$d:ih+$d:$size:$size:color=$c");
    }

    /** Crop a region. Null x/y centres it. */
    public function crop(string $input, string $output, int $width, int $height, ?int $x = null, ?int $y = null): string
    {
        $this->positive(['width' => $width, 'height' => $height]);
        $x ??= '(iw-ow)/2';
        $y ??= '(ih-oh)/2';

        return $this->filter($input, $output, "crop=$width:$height:$x:$y");
    }

    /* ------------------------------------------------------------ Geometry */

    /** Rotate clockwise by any angle. */
    public function rotate(string $input, string $output, float $degrees, string $background = 'black@0'): string
    {
        $this->finite('angle', $degrees);

        $turn = fmod(fmod($degrees, 360) + 360, 360);
        $c = $this->color($background);
        $rad = $this->num($turn) . '*PI/180';

        $vf = match ($turn) {
            0.0 => '',
            90.0 => 'transpose=clock',
            180.0 => 'hflip,vflip',
            270.0 => 'transpose=cclock',
            default => "format=rgba,rotate=$rad:ow=rotw($rad):oh=roth($rad):c=$c",
        };

        return $this->filter($input, $output, $vf);
    }

    public function flipHorizontal(string $input, string $output): string
    {
        return $this->filter($input, $output, 'hflip');
    }

    public function flipVertical(string $input, string $output): string
    {
        return $this->filter($input, $output, 'vflip');
    }

    /* --------------------------------------------------- Colour and effects */

    public function grayscale(string $input, string $output): string
    {
        return $this->filter($input, $output, 'format=rgba,hue=s=0');
    }

    public function sepia(string $input, string $output): string
    {
        return $this->filter(
            $input,
            $output,
            'format=rgba,colorchannelmixer=.393:.769:.189:0:.349:.686:.168:0:.272:.534:.131'
        );
    }

    public function invert(string $input, string $output): string
    {
        return $this->filter($input, $output, 'format=rgba,negate=negate_alpha=0');
    }

    /** brightness -1..1 (0), contrast 0..2 (1), saturation 0..3 (1), gamma 0.1..10 (1). */
    public function adjust(
        string $input,
        string $output,
        float $brightness = 0,
        float $contrast = 1,
        float $saturation = 1,
        float $gamma = 1
    ): string {
        $this->between('brightness', $brightness, -1, 1);
        $this->between('contrast', $contrast, 0, 2);
        $this->between('saturation', $saturation, 0, 3);
        $this->between('gamma', $gamma, 0.1, 10);

        return $this->filter($input, $output, sprintf(
            'eq=brightness=%F:contrast=%F:saturation=%F:gamma=%F',
            $brightness,
            $contrast,
            $saturation,
            $gamma
        ));
    }

    public function hue(string $input, string $output, float $degrees): string
    {
        $this->finite('hue', $degrees);

        return $this->filter($input, $output, 'hue=h=' . $this->num($degrees));
    }

    public function autoLevels(string $input, string $output): string
    {
        return $this->filter($input, $output, 'normalize');
    }

    public function blur(string $input, string $output, float $sigma = 5): string
    {
        $this->between('sigma', $sigma, 0, 1024);

        return $this->filter($input, $output, 'gblur=sigma=' . $this->num($sigma));
    }

    public function sharpen(string $input, string $output, float $amount = 1.0): string
    {
        $this->between('amount', $amount, -2, 5);

        return $this->filter($input, $output, 'unsharp=5:5:' . $this->num($amount));
    }

    public function denoise(string $input, string $output, float $strength = 4): string
    {
        $this->between('strength', $strength, 0, 100);

        return $this->filter($input, $output, $this->keepAlpha('hqdn3d=' . $this->num($strength)));
    }

    public function pixelate(string $input, string $output, int $block = 10): string
    {
        $block = max(2, $block);
        ['width' => $w, 'height' => $h] = $this->decodedSize($input);
        $sw = max(1, intdiv($w, $block));
        $sh = max(1, intdiv($h, $block));

        return $this->filter($input, $output, "scale=$sw:$sh,scale=$w:$h:flags=neighbor");
    }

    public function vignette(string $input, string $output): string
    {
        return $this->filter($input, $output, $this->keepAlpha('vignette'));
    }

    public function edges(string $input, string $output): string
    {
        return $this->filter($input, $output, $this->keepAlpha('edgedetect=low=0.1:high=0.3'));
    }

    /** 0 = invisible, 1 = opaque. Use PNG or WebP output. */
    public function opacity(string $input, string $output, float $alpha): string
    {
        $this->between('alpha', $alpha, 0, 1);
        return $this->filter($input, $output, 'format=rgba,colorchannelmixer=aa=' . $this->num($alpha));
    }

    /** Make a colour transparent (green screen, white background). Use PNG or WebP output. */
    public function removeColor(
        string $input,
        string $output,
        string $color = '0x00FF00',
        float $similarity = 0.1,
        float $blend = 0.05
    ): string {
        $this->between('similarity', $similarity, 0.00001, 1);
        $this->between('blend', $blend, 0, 1);

        $c = $this->color($color);

        return $this->filter(
            $input,
            $output,
            "format=rgba,colorkey=$c:{$this->num($similarity)}:{$this->num($blend)}"
        );
    }

    /** Escape hatch for any other filter. NEVER pass user input here. */
    public function applyFilter(string $input, string $output, string $filterGraph): string
    {
        return $this->filter($input, $output, $filterGraph);
    }

    /* ---------------------------------------------------- Overlay and text */

    /** position: top-left, top-right, bottom-left, bottom-right, center */
    public function watermark(
        string $input,
        string $mark,
        string $output,
        string $position = 'bottom-right',
        int $margin = 10,
        float $opacity = 1.0
    ): string {
        $this->between('opacity', $opacity, 0, 1);

        [$x, $y] = $this->position($position, $margin, 'W', 'H', 'w', 'h');
        $graph = "[1:v]format=rgba,colorchannelmixer=aa={$this->num($opacity)}[m];"
            . "[0:v][m]overlay=$x:$y:format=auto";

        return $this->compose([$input, $mark], $output, $graph);
    }

    /** Blend two images. Modes include average, multiply, screen, overlay, difference. */
    public function blend(string $base, string $top, string $output, string $mode = 'average', float $opacity = 1.0): string
    {
        $this->between('opacity', $opacity, 0, 1);
        if (!preg_match('/^[a-z0-9]+$/', $mode)) {
            throw new InvalidArgumentException('Invalid blend mode.');
        }
        ['width' => $w, 'height' => $h] = $this->decodedSize($base);
        $graph = "[0:v]format=gbrp[a];[1:v]scale=$w:$h,format=gbrp[b];"
            . "[a][b]blend=all_mode=$mode:all_opacity={$this->num($opacity)}";

        return $this->compose([$base, $top], $output, $graph);
    }

    /** Draw text. Needs an ffmpeg build with drawtext (libfreetype). */
    public function text(
        string $input,
        string $output,
        string $text,
        string $fontFile,
        int $size = 32,
        string $color = 'white',
        string $position = 'bottom-left',
        int $margin = 10
    ): string {
        $this->positive(['text size' => $size]);

        [$x, $y] = $this->position($position, $margin, 'w', 'h', 'tw', 'th');

        // The text goes through a file so it can never be read as filter syntax.
        $tmp = tempnam(sys_get_temp_dir(), 'txt');
        if ($tmp === false) {
            throw new RuntimeException('Could not create a temporary text file.');
        }

        try {
            if (file_put_contents($tmp, $text) !== strlen($text)) {
                throw new RuntimeException('Could not write the temporary text file.');
            }

            return $this->filter($input, $output, sprintf(
                'drawtext=fontfile=%s:textfile=%s:expansion=none:fontsize=%d:fontcolor=%s:x=%s:y=%s',
                $this->filterPath($this->realFile($fontFile)),
                $this->filterPath($tmp),
                $size,
                $this->color($color),
                $x,
                $y
            ));
        } finally {
            @unlink($tmp);
        }
    }

    /* -------------------------------------------------------- Multi-image */

    /** Side by side, all scaled to the same height. */
    public function stackHorizontal(array $inputs, string $output, int $height = 400): string
    {
        $this->positive(['height' => $height]);
        return $this->stack($inputs, $output, "scale=-2:$height", 'hstack');
    }

    /** Top to bottom, all scaled to the same width. */
    public function stackVertical(array $inputs, string $output, int $width = 400): string
    {
        $this->positive(['width' => $width]);
        return $this->stack($inputs, $output, "scale=$width:-2", 'vstack');
    }

    /** Collage with equal cells, filled left to right. */
    public function grid(array $inputs, string $output, int $columns = 3, int $cellW = 300, int $cellH = 300): string
    {
        $this->positive(['cell width' => $cellW, 'cell height' => $cellH]);
        $inputs = array_values($inputs);
        $n = count($inputs);
        if ($n < 2 || $columns < 1) {
            throw new InvalidArgumentException('A grid needs at least 2 images and 1 column.');
        }

        $graph = '';
        $labels = '';
        $layout = [];
        foreach ($inputs as $i => $_) {
            $graph .= "[$i:v]scale=$cellW:$cellH:force_original_aspect_ratio=increase,"
                . "crop=$cellW:$cellH,setsar=1,format=rgba[c$i];";
            $labels .= "[c$i]";
            $layout[] = (($i % $columns) * $cellW) . '_' . (intdiv($i, $columns) * $cellH);
        }
        $graph .= "{$labels}xstack=inputs=$n:layout=" . implode('|', $layout) . ':fill=white';

        return $this->compose($inputs, $output, $graph);
    }

    /** Build an animated GIF/WebP/APNG, or an MP4 slideshow, from images. */
    public function animate(
        array $inputs,
        string $output,
        float $secondsPerImage = 1.0,
        int $width = 640,
        int $height = 480
    ): string {
        $this->positive(['seconds per image' => $secondsPerImage, 'width' => $width, 'height' => $height]);

        if (!$inputs) {
            throw new InvalidArgumentException('No input images.');
        }
        $ext = $this->extension($output);
        $args = [];
        $graph = '';
        $labels = '';

        foreach (array_values($inputs) as $i => $file) {
            array_push($args, ...$this->inputArgs($file));
            // Hold the first frame, so stills and GIFs behave the same.
            $graph .= "[$i:v]trim=end_frame=1,loop=loop=-1:size=1,setpts=N/(25*TB),"
                . "trim=duration={$this->num($secondsPerImage)},fps=25,"
                . "scale=$width:$height:force_original_aspect_ratio=decrease,"
                . "pad=$width:$height:(ow-iw)/2:(oh-ih)/2,setsar=1,format=rgba[f$i];";
            $labels .= "[f$i]";
        }
        $graph .= $labels . 'concat=n=' . count($inputs) . ':v=1:a=0';

        $encode = match ($ext) {
            'gif' => ['-loop', '0'],
            'webp' => ['-c:v', 'libwebp', '-loop', '0'],
            'apng' => ['-f', 'apng', '-plays', '0'],
            'mp4' => ['-c:v', 'libx264', '-movflags', '+faststart'],
            default => throw new InvalidArgumentException('Use gif, webp, apng or mp4.'),
        };
        $graph .= match ($ext) {
            'gif' => ',split[a][b];[a]palettegen[p];[b][p]paletteuse',
            'mp4' => ',pad=ceil(iw/2)*2:ceil(ih/2)*2,format=yuv420p',
            default => '',
        };

        return $this->write(
            [...$args, '-filter_complex', "{$graph}[out]", '-map', '[out]', ...$encode],
            $inputs,
            $output
        );
    }

    /* -------------------------------------------------- Video / animation */

    /** Grab one frame from a video or animation. */
    public function extractFrame(string $input, string $output, float $second = 0): string
    {
        $this->between('position in seconds', $second, 0, PHP_INT_MAX);

        return $this->write([
            '-ss',
            $this->num($second),
            ...$this->inputArgs($input),
            '-frames:v',
            '1',
            ...$this->encoder($this->extension($output), null),
        ], [$input], $output);
    }

    /**
     * Split a video or animation into numbered images. Use an empty directory.
     * (ffmpeg cannot decode animated WebP.)
     *
     * @return string[] Paths of the frames
     */
    public function extractFrames(string $input, string $directory, ?float $fps = null, string $format = 'png'): array
    {
        if ($fps !== null) {
            $this->positive(['fps' => $fps]);
        }
        if (!preg_match('/^(png|jpg|bmp|tiff)$/', $format)) {
            throw new InvalidArgumentException('Use png, jpg, bmp or tiff.');
        }
        $created = !is_dir($directory);
        if ($created && !mkdir($directory, 0755, true)) {
            throw new RuntimeException("Cannot create directory: $directory");
        }
        if (preg_grep('/^frame_\d+\./', scandir($directory))) {
            throw new InvalidArgumentException("Directory already holds frames: $directory");
        }
        $vf = $fps !== null ? ['-vf', 'fps=' . $this->num($fps)] : ['-fps_mode', 'passthrough'];
        $real = realpath($directory);
        if ($real === false) {
            throw new RuntimeException("Cannot resolve directory: $directory");
        }
        $pattern = str_replace('%', '%%', $real) . DIRECTORY_SEPARATOR . "frame_%05d.$format";

        try {
            $this->run([
                $this->ffmpeg,
                '-hide_banner',
                '-nostdin',
                '-v',
                'error',
                '-y',
                ...$this->inputArgs($input),
                ...$vf,
                $pattern,
            ]);
        } catch (\Throwable $e) {
            // Remove partial frames, and the directory if this call made it.
            array_map('unlink', array_map(
                fn($f) => $real . DIRECTORY_SEPARATOR . $f,
                preg_grep('/^frame_\d+\./', scandir($real))
            ));
            if ($created) {
                @rmdir($real);
            }
            throw $e;
        }

        $files = array_filter(
            scandir($directory),
            fn($f) => preg_match('/^frame_\d+\.' . $format . '$/', $f)
        );

        return array_values(array_map(fn($f) => $directory . DIRECTORY_SEPARATOR . $f, $files));
    }

    /** Contact sheet of frames sampled from a video or animation. */
    public function spriteSheet(
        string $input,
        string $output,
        int $columns = 4,
        int $rows = 4,
        int $tileWidth = 160,
        float $fps = 1
    ): string {
        $this->positive(['columns' => $columns, 'rows' => $rows, 'tile width' => $tileWidth, 'fps' => $fps]);

        return $this->write([
            ...$this->inputArgs($input),
            '-vf',
            "fps={$this->num($fps)},scale=$tileWidth:-2,tile={$columns}x{$rows}",
            '-frames:v',
            '1',
            ...$this->encoder($this->extension($output), null),
        ], [$input], $output);
    }

    /* ------------------------------------------------------------ Analysis */

    /**
     * Structural similarity of two images: 1.0 = identical.
     * The second image is scaled to the size of the first.
     */
    public function compare(string $first, string $second): float
    {
        ['width' => $w, 'height' => $h] = $this->decodedSize($first);

        $log = $this->run([
            $this->ffmpeg,
            '-hide_banner',
            '-nostdin',
            ...$this->inputArgs($first),
            ...$this->inputArgs($second),
            '-filter_complex',
            "[0:v]format=gbrp[a];[1:v]scale=$w:$h,format=gbrp[b];[a][b]ssim",
            '-frames:v',
            '1',
            '-f',
            'null',
            '-',
        ])['stderr'];

        if (!preg_match('/All:([0-9.]+)/', $log, $m)) {
            throw new RuntimeException('Could not read the SSIM score.');
        }

        return (float) $m[1];
    }

    /* ----------------------------------------------------------- Internals */

    /**
     * Size of the frame the filters receive. It differs from info() when
     * ffmpeg rotates a photo according to its EXIF orientation.
     */
    protected function decodedSize(string $input): array
    {
        $log = $this->run([
            $this->ffmpeg,
            '-hide_banner',
            '-nostdin',
            ...$this->inputArgs($input),
            '-vf',
            'showinfo',
            '-frames:v',
            '1',
            '-f',
            'null',
            '-',
        ])['stderr'];

        if (!preg_match('/ s:(\d+)x(\d+) /', $log, $m)) {
            throw new RuntimeException("Could not read the image size: $input");
        }

        return ['width' => (int) $m[1], 'height' => (int) $m[2]];
    }

    /** Apply a filter to the colour channels and put the original alpha back. */
    protected function keepAlpha(string $vf): string
    {
        return "format=rgba,split[colour][mask];[mask]alphaextract[alpha];"
            . "[colour]$vf,format=rgba[done];[done][alpha]alphamerge";
    }

    /** Single input, single filter chain. */
    protected function filter(string $input, string $output, string $vf, ?int $quality = null): string
    {
        $graph = '[0:v]' . ($vf !== '' ? $vf : 'null');

        return $this->compose([$input], $output, $graph, $quality);
    }

    /** Run a filter graph whose final output is unlabelled. */
    protected function compose(array $inputs, string $output, string $graph, ?int $quality = null): string
    {
        $ext = $this->extension($output);
        $args = [];
        foreach ($inputs as $file) {
            array_push($args, ...$this->inputArgs($file));
        }

        // Formats without transparency: flatten onto white.
        if (in_array($ext, ['jpg', 'jpeg', 'bmp', 'avif'], true)) {
            $graph .= ',format=rgba,split[u][f];[u]drawbox=c=white:t=fill:replace=1[bg];'
                . '[bg][f]overlay=format=auto';
        }
        // GIF needs its own palette to look good.
        if ($ext === 'gif') {
            $graph .= ',split[g1][g2];[g1]palettegen=reserve_transparent=1[pal];[g2][pal]paletteuse';
        }

        // GIF and WebP keep all frames; other formats get one.
        $frames = in_array($ext, ['gif', 'webp'], true) ? ['-loop', '0'] : ['-frames:v', '1'];

        return $this->write([
            ...$args,
            '-filter_complex',
            "{$graph}[out]",
            '-map',
            '[out]',
            '-map_metadata',
            '-1',
            ...$frames,
            ...$this->encoder($ext, $quality),
        ], $inputs, $output);
    }

    protected function stack(array $inputs, string $output, string $scale, string $filter): string
    {
        $inputs = array_values($inputs);
        if (count($inputs) < 2) {
            throw new InvalidArgumentException('Stacking needs at least 2 images.');
        }
        $graph = '';
        $labels = '';
        foreach ($inputs as $i => $_) {
            $graph .= "[$i:v]$scale,setsar=1,format=rgba[s$i];";
            $labels .= "[s$i]";
        }

        return $this->compose($inputs, $output, $graph . $labels . "$filter=inputs=" . count($inputs));
    }

    protected function encoder(string $ext, ?int $quality): array
    {
        $q = $quality === null ? null : max(1, min(100, $quality));

        return match ($ext) {
            // mjpeg scale: 2 (best) to 31 (worst)
            'jpg', 'jpeg' => ['-q:v', (string) (int) round(31 - (($q ?? 90) - 1) * 29 / 99), '-update', '1'],
            'png' => ['-compression_level', '9', '-update', '1'],
            'bmp', 'tiff' => ['-update', '1'],
            'webp' => ['-c:v', 'libwebp', '-quality', (string) ($q ?? 80)],
            'avif' => [
                '-c:v',
                'libaom-av1',
                '-still-picture',
                '1',
                '-pix_fmt',
                'yuv420p',
                '-crf',
                (string) (int) round((100 - ($q ?? 65)) * 63 / 100),
                '-b:v',
                '0'
            ],
            'gif', 'ico' => [],
            default => throw new InvalidArgumentException("Unsupported output format: $ext"),
        };
    }

    protected function write(array $args, array $inputs, string $output): string
    {
        $target = realpath($output);
        foreach ($inputs as $in) {
            if ($target !== false && $target === realpath($in)) {
                throw new InvalidArgumentException('Output must differ from the input.');
            }
        }

        // Write beside the target, then rename: a failed run never damages an existing file.
        $tmp = dirname($output) . DIRECTORY_SEPARATOR
            . '.tmp_' . bin2hex(random_bytes(8)) . '.' . $this->extension($output);

        try {
            $this->run([$this->ffmpeg, '-hide_banner', '-nostdin', '-v', 'error', '-y', ...$args, $tmp]);

            clearstatcache(true, $tmp);
            if (!is_file($tmp) || filesize($tmp) === 0) {
                throw new RuntimeException("ffmpeg produced no output: $output");
            }
            if (!rename($tmp, $output)) {
                throw new RuntimeException("Could not write: $output");
            }
        } finally {
            if (is_file($tmp)) {
                unlink($tmp);
            }
        }

        return $output;
    }

    /** @return array{stdout: string, stderr: string} */
    protected function run(array $command): array
    {
        $this->ensureAvailable();

        // Temp files instead of pipes: no deadlocks, and it also works on Windows.
        $out = tmpfile();
        $err = tmpfile();
        if ($out === false || $err === false) {
            throw new RuntimeException('Could not create temporary files.');
        }
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $process = proc_open($command, [0 => ['file', $null, 'r'], 1 => $out, 2 => $err], $pipes);

        if (!is_resource($process)) {
            throw new RuntimeException('Could not start process.');
        }

        $deadline = microtime(true) + $this->timeout;
        while (($status = proc_get_status($process))['running']) {
            if (microtime(true) > $deadline) {
                proc_terminate($process, 9);
                proc_close($process);
                throw new RuntimeException("Process timed out after {$this->timeout}s.");
            }
            usleep(20000);
        }
        proc_close($process);

        rewind($out);
        rewind($err);
        $result = ['stdout' => stream_get_contents($out), 'stderr' => stream_get_contents($err)];

        if ($status['exitcode'] !== 0) {
            throw new RuntimeException('Command failed: ' . trim($result['stderr']));
        }

        return $result;
    }

    private function locate(string $binary, ?string $dir = null): ?string
    {
        $isWindows = PHP_OS_FAMILY === 'Windows';
        $name = $isWindows ? "$binary.exe" : $binary;

        // 1. If a specific directory is provided, check it directly
        if ($dir !== null) {
            $cleanDir = rtrim($dir, '/\\');
            $path = $cleanDir . DIRECTORY_SEPARATOR . $name;
            return (is_file($path) && is_executable($path)) ? $path : null;
        }

        // 2. Otherwise, ask the system shell to locate the binary
        $escaped = escapeshellarg($binary);
        $cmd = $isWindows ? "which $escaped 2>NUL" : "command -v $escaped 2>/dev/null";

        $output = shell_exec($cmd);
        
        if (empty($output)) {
            return null;
        }

        // `where` on Windows can return multiple lines; grab the first match
        $lines = preg_split('/\r\n|\r|\n/', trim($output));
        $foundPath = $lines[0] ?? '';

        if ($foundPath !== '' && is_file($foundPath)) {
            return dirname($foundPath);
        }

        return null;
    }


    private function realFile(string $path): string
    {
        $real = realpath($path);
        if ($real === false || !is_file($real)) {
            throw new InvalidArgumentException("File not found: $path");
        }

        return $real;
    }

    /** Input options for one local file. */
    private function inputArgs(string $path): array
    {
        $file = $this->input($path);
        $args = ['-protocol_whitelist', 'file,pipe'];

        // Without this, "%d" in a file or folder name is read as a frame sequence.
        if (str_contains($file, '%') && preg_match('/\.(png|jpe?g|bmp|tiff?|webp)$/i', $file)) {
            array_push($args, '-f', 'image2', '-pattern_type', 'none');
        }

        return [...$args, '-i', $file];
    }

    /** "file:" stops ffmpeg treating a name as a URL or protocol. */
    private function input(string $path): string
    {
        return 'file:' . $this->realFile($path);
    }

    private function extension(string $path): string
    {
        return strtolower(pathinfo($path, PATHINFO_EXTENSION));
    }

    private function filterPath(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        if (str_contains($path, "'")) {
            throw new InvalidArgumentException('Font and temp paths cannot contain an apostrophe.');
        }

        return "'" . str_replace(':', '\\:', $path) . "'";
    }

    private function color(string $color): string
    {
        if (!preg_match('/^(#|0x)?[A-Za-z0-9]+(@(0|1|0?\.\d+))?$/', $color)) {
            throw new InvalidArgumentException("Invalid colour: $color");
        }

        return str_replace('#', '0x', $color);
    }

    private function position(string $pos, int $m, string $W, string $H, string $w, string $h): array
    {
        if ($m < 0) {
            throw new InvalidArgumentException('The margin cannot be negative.');
        }

        return match ($pos) {
            'top-left' => ["$m", "$m"],
            'top-right' => ["$W-$w-$m", "$m"],
            'bottom-left' => ["$m", "$H-$h-$m"],
            'bottom-right' => ["$W-$w-$m", "$H-$h-$m"],
            'center' => ["($W-$w)/2", "($H-$h)/2"],
            default => throw new InvalidArgumentException("Unknown position: $pos"),
        };
    }

    private function positive(array $values): void
    {
        foreach ($values as $name => $value) {
            if (!($value > 0) || is_infinite($value)) {
                throw new InvalidArgumentException("The $name must be greater than 0.");
            }
        }
    }

    private function finite(string $name, float $value): void
    {
        if (!is_finite($value)) {
            throw new InvalidArgumentException("The $name must be a finite number.");
        }
    }

    private function between(string $name, float $value, float $min, float $max): void
    {
        if (!($value >= $min && $value <= $max)) {
            throw new InvalidArgumentException("The $name must be between $min and $max.");
        }
    }

    private function num(float $value): string
    {
        return sprintf('%F', $value);
    }
}
