# ImageProcessor

`Simp\Pindrop\FileSystem\ImageProcessor` processes images using ffmpeg and ffprobe.

## Requirements

- PHP 8.0 or newer, with `proc_open()` enabled
- ffmpeg and ffprobe, installed and executable
- ffmpeg 5.1 or newer for `extractFrames()` without an `$fps` value
- Some features depend on the ffmpeg build: WebP (libwebp), AVIF (libaom), MP4 (libx264), `text()` (libfreetype)

Tested with PHP 8.3 and ffmpeg 6.1.1.

## Setup

```php
use Simp\Pindrop\FileSystem\ImageProcessor;

$images = new ImageProcessor();                 // search PATH, 120 s timeout
$images = new ImageProcessor('/usr/bin', 180);  // custom directory and timeout

if (!$images->isAvailable()) {
    // ffmpeg, ffprobe or proc_open is missing
}
```

The constructor does not throw if the binaries are missing. Each action checks for them and throws `RuntimeException`. The timeout must be greater than 0 and applies to each command.

## Common behaviour

- Methods that create a file return the output path. `extractFrames()` returns an array of paths.
- The output extension picks the format: `jpg`, `jpeg`, `png`, `webp`, `avif`, `gif`, `bmp`, `tiff` or `ico`. `animate()` accepts `gif`, `webp`, `apng` or `mp4`.
- An existing output file is replaced only if processing succeeds.
- The output must not be the same file as an input.
- The output directory must already exist (`extractFrames()` creates its own).
- JPEG and BMP have no transparency, so transparent areas become white.
- `quality` runs from 1 to 100. It affects JPEG, WebP and AVIF. PNG is lossless.
- Colours are names (`white`) or hex (`#ff0000`, `0xff0000`), with optional opacity (`black@0.5`).

## Information

| Method | Returns |
|---|---|
| `probe($input)` | Raw ffprobe data: `streams` and `format` |
| `info($input)` | `width`, `height`, `codec`, `pixel_format`, `frames` (may be null), `size` in bytes, `tags` |
| `isImage($input)` | `true` if the file is an image and its first frame decodes |

```php
$data = $images->probe('photo.jpg');
$info = $images->info('photo.jpg');
$ok   = $images->isImage('upload.webp');
```

`isImage()` throws, rather than returning `false`, if the file is missing or ffmpeg is unavailable.

## Format and size

```php
$images->convert('a.png', 'a.webp', 80);              // quality is optional
$images->compress('a.jpg', 'small.jpg', 75);          // default quality 75
$images->stripMetadata('a.jpg', 'clean.jpg');

$images->resize('a.jpg', 'b.jpg', 800);               // keep aspect ratio
$images->resize('a.jpg', 'b.jpg', null, 600);
$images->resize('a.jpg', 'b.jpg', 800, 600);          // exact size, may distort
$images->fit('a.jpg', 'b.jpg', 800, 600);             // never crops or enlarges
$images->thumbnail('a.jpg', 'b.jpg', 300, 300);       // fill and centre crop
$images->pad('a.jpg', 'b.jpg', 800, 600, 'white');    // fit on an exact canvas
$images->border('a.jpg', 'b.png', 10, 'black');
$images->crop('a.jpg', 'b.jpg', 400, 300);            // from the centre
$images->crop('a.jpg', 'b.jpg', 400, 300, 100, 50);   // from x=100, y=50
```

`stripMetadata()` re-encodes the image without copying metadata. EXIF, GPS and colour profile removal has not been tested, so verify it if privacy matters.

## Geometry

```php
$images->rotate('a.jpg', 'b.jpg', 90);                // clockwise
$images->rotate('a.png', 'b.png', 30, 'black@0');     // transparent corners
$images->flipHorizontal('a.jpg', 'b.jpg');
$images->flipVertical('a.jpg', 'b.jpg');
```

## Colour and effects

```php
$images->grayscale('a.jpg', 'b.jpg');
$images->sepia('a.jpg', 'b.jpg');
$images->invert('a.png', 'b.png');                    // keeps transparency
$images->adjust('a.jpg', 'b.jpg', 0.1, 1.2, 1.3, 1.0);
$images->hue('a.jpg', 'b.jpg', 90);                   // degrees
$images->autoLevels('a.jpg', 'b.jpg');
$images->blur('a.jpg', 'b.jpg', 5);                   // sigma
$images->sharpen('a.jpg', 'b.jpg', 1.5);              // amount
$images->denoise('a.jpg', 'b.jpg', 4);                // strength
$images->pixelate('a.jpg', 'b.jpg', 12);              // block size, at least 2
$images->vignette('a.jpg', 'b.jpg');
$images->edges('a.jpg', 'b.jpg');
```

`adjust()` ranges:

| Parameter | Range | Default |
|---|---|---|
| brightness | -1 to 1 | 0 |
| contrast | 0 to 2 | 1 |
| saturation | 0 to 3 | 1 |
| gamma | 0.1 to 10 | 1 |

## Transparency

Use PNG or WebP output.

```php
$images->opacity('a.png', 'b.png', 0.5);              // 0 to 1
$images->removeColor('green.png', 'b.png', '0x00FF00', 0.1, 0.05);
```

The last two arguments of `removeColor()` are colour similarity and edge blend.

## Watermark, blend and text

Positions: `top-left`, `top-right`, `bottom-left`, `bottom-right`, `center`.

```php
// position, margin, opacity (0 to 1)
$images->watermark('a.jpg', 'logo.png', 'b.jpg', 'bottom-right', 20, 0.7);

// mode (average, multiply, screen, overlay, difference...), opacity (0 to 1)
$images->blend('base.jpg', 'top.png', 'b.jpg', 'multiply', 0.8);

// text, font file, size, colour, position, margin
$images->text('a.jpg', 'b.jpg', 'Hello', '/path/to/font.ttf', 32, 'white', 'bottom-left', 20);
```

`blend()` scales the top image to the size of the base. Font paths cannot contain an apostrophe.

## Multiple images

The stack and grid methods need at least two images.

```php
$files = ['1.jpg', '2.jpg', '3.jpg', '4.jpg'];

$images->stackHorizontal($files, 'row.jpg', 400);     // common height
$images->stackVertical($files, 'column.jpg', 400);    // common width
$images->grid($files, 'grid.jpg', 2, 300, 300);       // columns, cell width, cell height

// seconds per image, width, height
$images->animate($files, 'show.gif', 2, 640, 480);
```

`grid()` crops images to fill each cell. `animate()` pads them to fit, and uses only the first frame of an animated input.

## Video and animation

```php
$images->extractFrame('video.mp4', 'poster.jpg', 10);  // at 10 seconds

// directory, fps (null = every frame), format (png, jpg, bmp, tiff)
$frames = $images->extractFrames('video.mp4', '/tmp/frames-123', 1, 'png');

// columns, rows, tile width, frames sampled per second
$images->spriteSheet('video.mp4', 'sheet.jpg', 4, 4, 160, 1);
```

`extractFrames()` requires a directory with no existing `frame_` files. ffmpeg cannot read animated WebP.

## Comparison

```php
$score = $images->compare('original.jpg', 'compressed.jpg');
```

Returns the SSIM score. `1.0` means identical, and lower values mean greater differences. The second image is scaled to the size of the first.

## Custom filters

```php
$images->applyFilter('a.jpg', 'b.jpg', 'hflip,vflip');
```

**Never pass user input into the filter string.**

## Errors

| Exception | When |
|---|---|
| `InvalidArgumentException` | Missing input file, invalid argument, unsupported format |
| `RuntimeException` | ffmpeg unavailable, command failed, timeout, output not written |
| `JsonException` | ffprobe returned invalid JSON |

```php
try {
    $images->thumbnail('a.jpg', 'thumb.jpg', 300, 300);
} catch (InvalidArgumentException $e) {
    // bad input
} catch (RuntimeException $e) {
    // processing failed
}
```

Error messages can include server paths and ffmpeg output. Log them instead of showing them to users.

## User uploads

Before processing uploads, limit the file size, check the file with `isImage()`, limit its dimensions with `info()`, and generate the output filename yourself.
