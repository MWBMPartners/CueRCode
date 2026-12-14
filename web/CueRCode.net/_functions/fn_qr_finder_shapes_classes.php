<?php
/**
 * ==============================================================================
 * 🔳 CueRCode - The output classes that draw solid corner markers (#194)
 * ==============================================================================
 *
 * Path: _functions/fn_qr_finder_shapes_classes.php
 *
 * WHAT THIS IS (plain English):
 *   Small subclasses of the QR library's own PNG, JPEG, GIF, WebP, SVG and
 *   PDF writers. Each draws the code exactly as the library does, then
 *   draws the three corner markers on top as SOLID shapes in the chosen
 *   style (qrFinderShapeList(), fn_qr_finder_shapes.php). The SVG writer
 *   also puts one solid background behind round or dotted modules. They
 *   are used only for round or dotted modules (qrFinderShapesNeeded()).
 *
 *   CueRCodeFpdf also places PNG pictures from memory, for PDFs drawn as
 *   a picture (qrPdfFromPicture(), fn_qr_generate.php; #197 M1).
 *
 *   Loaded ONLY through qrFinderShapeClassesLoad(), after the library: the
 *   classes below extend its classes, so this file must never be loaded on
 *   its own (it defines classes only, nothing runs).
 *
 * @package     CueRCode
 * @subpackage  QRGeneration
 * @copyright   2025–2026 MWBM Partners Ltd
 * @version     1.0.0
 * @since       2026-11-29 (#194)
 * @see         _functions/fn_qr_finder_shapes.php
 */

// ==============================================================================
// 🚫 Direct access protection
// ==============================================================================
if (isset($_SERVER['SCRIPT_FILENAME'])) {
    $finderClassesScriptFilename = $_SERVER['SCRIPT_FILENAME'];
} else {
    $finderClassesScriptFilename = '';
}
if (basename($finderClassesScriptFilename) === basename(__FILE__)) {
    if (!headers_sent()) {
        header('HTTP/1.1 403 Forbidden');
    }
    exit('Access denied.');
}
unset($finderClassesScriptFilename);

use chillerlan\QRCode\QROptions;
use chillerlan\QRCode\Data\QRMatrix;
use chillerlan\QRCode\Output\QRGdImagePNG;
use chillerlan\QRCode\Output\QRGdImageJPEG;
use chillerlan\QRCode\Output\QRGdImageGIF;
use chillerlan\QRCode\Output\QRGdImageWEBP;
use chillerlan\QRCode\Output\QRMarkupSVG;
use chillerlan\QRCode\Output\QRFpdf;

/**
 * ⚙️ The library's options, plus the two corner-marker choices the writers
 *    below need (the library itself has no setting for them).
 */
class CueRCodeQROptions extends QROptions
{
    /** @var string Corner-marker border: square | round | circle | extra-rounded */
    protected string $cuercodeMarkerBorder = 'square';

    /** @var string Corner-marker centre: square | round | circle | diamond */
    protected string $cuercodeMarkerCentre = 'square';
}

/**
 * 🏭 The library's renderer, which picks its writer from the output type
 *    only; this one uses CueRCode's writer named in the options instead
 *    (only ever one of the classes in this file).
 */
class CueRCodeQRCode extends \chillerlan\QRCode\QRCode
{
    /**
     * 🖌️ CueRCode's writer when the options name one, otherwise the library's.
     *
     * @param QRMatrix $matrix
     * @return \chillerlan\QRCode\Output\QROutputInterface
     */
    protected function initOutputInterface(QRMatrix $matrix): \chillerlan\QRCode\Output\QROutputInterface
    {
        $writer = $this->options->outputInterface;
        if ($this->options instanceof CueRCodeQROptions && is_string($writer) && in_array($writer, ['CueRCodeQRGdImagePNG', 'CueRCodeQRGdImageJPEG', 'CueRCodeQRGdImageGIF', 'CueRCodeQRGdImageWEBP', 'CueRCodeQRMarkupSVG', 'CueRCodeQRFpdf'], true)) {
            return new $writer($this->options, $matrix);
        }

        return parent::initOutputInterface($matrix);
    }
}

/**
 * 📐 What every writer below shares: where the three markers are and which
 *    shapes draw them (none when both choices are square).
 */
trait CueRCodeFinderShapesCommon
{
    /**
     * 📐 Each marker's top-left module with the shapes that draw it, or an
     *    empty list when the library's own square markers are kept.
     *
     * @return array<int, array{x: int, y: int, shapes: array<int, array<string, mixed>>}>
     */
    protected function cuercodeFinders(): array
    {
        if (!($this->options instanceof CueRCodeQROptions)) {
            return [];
        }
        $border = (string) $this->options->cuercodeMarkerBorder;
        $centre = (string) $this->options->cuercodeMarkerCentre;
        if ($border === 'square' && $centre === 'square') {
            return [];
        }

        $quietZone = 0;
        if ($this->options->addQuietzone) {
            $quietZone = (int) $this->options->quietzoneSize;
        }
        $shapes  = qrFinderShapeList($border, $centre);
        $finders = [];
        foreach (qrFinderOrigins($this->matrix->getSize(), $quietZone) as $origin) {
            $finders[] = ['x' => $origin[0], 'y' => $origin[1], 'shapes' => $shapes];
        }

        return $finders;
    }

    /**
     * 🎨 The library's colour for a shape's tone (as this writer stores colours).
     *
     * @param string $tone dark | light | dot
     * @return mixed
     */
    protected function cuercodeToneColour(string $tone): mixed
    {
        if ($tone === 'light') {
            return $this->getModuleValue(QRMatrix::M_FINDER);
        }
        if ($tone === 'dot') {
            return $this->getModuleValue(QRMatrix::M_FINDER_DOT);
        }

        return $this->getModuleValue(QRMatrix::M_FINDER_DARK);
    }
}

/**
 * 🖼️ The PNG, JPEG, GIF and WebP writers: draw as the library does, then the
 *    solid markers, at the library's own (upscaled) drawing size, so they
 *    are smoothed exactly like the round modules.
 */
trait CueRCodeFinderShapesGd
{
    use CueRCodeFinderShapesCommon;

    /**
     * 🖌️ The library's drawing, then the corner markers.
     *
     * @return void
     */
    protected function drawImage(): void
    {
        parent::drawImage();

        $scale = (int) $this->scale;
        foreach ($this->cuercodeFinders() as $finder) {
            foreach ($finder['shapes'] as $shape) {
                $colour = (int) $this->cuercodeToneColour((string) $shape['tone']);
                $x0 = (int) round(($finder['x'] + (float) $shape['x']) * $scale);
                $y0 = (int) round(($finder['y'] + (float) $shape['y']) * $scale);
                $x1 = (int) round(($finder['x'] + (float) $shape['x'] + (float) $shape['w']) * $scale) - 1;
                $y1 = (int) round(($finder['y'] + (float) $shape['y'] + (float) $shape['h']) * $scale) - 1;
                if ((string) $shape['tone'] === 'light' && (float) $shape['w'] === 7.0) {
                    // 🧽 The library's own squares end one pixel further
                    //    (imagefilledrectangle() includes its last pixel), so
                    //    the clearing reaches it too: no thin dark edge left.
                    $x1++;
                    $y1++;
                }

                if ($shape['kind'] === 'circle') {
                    imagefilledellipse($this->image, intdiv($x0 + $x1 + 1, 2), intdiv($y0 + $y1 + 1, 2), $x1 - $x0 + 1, $y1 - $y0 + 1, $colour);
                } elseif ($shape['kind'] === 'diamond') {
                    $midX = intdiv($x0 + $x1 + 1, 2);
                    $midY = intdiv($y0 + $y1 + 1, 2);
                    imagefilledpolygon($this->image, [$midX, $y0, $x1, $midY, $midX, $y1, $x0, $midY], $colour);
                } else {
                    $radius = (int) round((float) $shape['r'] * $scale);
                    if ($radius <= 0) {
                        imagefilledrectangle($this->image, $x0, $y0, $x1, $y1, $colour);
                        continue;
                    }
                    // ⬛ A rounded rectangle: two crossing bars and four round corners.
                    imagefilledrectangle($this->image, $x0 + $radius, $y0, $x1 - $radius, $y1, $colour);
                    imagefilledrectangle($this->image, $x0, $y0 + $radius, $x1, $y1 - $radius, $colour);
                    foreach ([[$x0 + $radius, $y0 + $radius], [$x1 - $radius, $y0 + $radius], [$x0 + $radius, $y1 - $radius], [$x1 - $radius, $y1 - $radius]] as $corner) {
                        imagefilledellipse($this->image, $corner[0], $corner[1], $radius * 2, $radius * 2, $colour);
                    }
                }
            }
        }
    }
}

/** 🖼️ PNG with solid corner markers. */
class CueRCodeQRGdImagePNG extends QRGdImagePNG
{
    use CueRCodeFinderShapesGd;
}

/** 🖼️ JPEG with solid corner markers. */
class CueRCodeQRGdImageJPEG extends QRGdImageJPEG
{
    use CueRCodeFinderShapesGd;
}

/** 🖼️ GIF with solid corner markers. */
class CueRCodeQRGdImageGIF extends QRGdImageGIF
{
    use CueRCodeFinderShapesGd;
}

/** 🖼️ WebP with solid corner markers. */
class CueRCodeQRGdImageWEBP extends QRGdImageWEBP
{
    use CueRCodeFinderShapesGd;
}

/**
 * ✏️ SVG: one solid background behind round or dotted modules (the library
 *    leaves the gaps between them empty), then the modules, then the solid
 *    corner markers.
 */
class CueRCodeQRMarkupSVG extends QRMarkupSVG
{
    use CueRCodeFinderShapesCommon;

    /**
     * 🧾 The library's <svg> header, then the background.
     *
     * @return string
     */
    protected function header(): string
    {
        $header = parent::header();
        if ($this::moduleValueIsValid($this->options->bgColor)) {
            [$width, $height] = $this->getOutputDimensions();
            $header .= '<rect class="qr-background" x="0" y="0" width="' . $width . '" height="' . $height . '" fill="'
                . htmlspecialchars((string) $this->options->bgColor, ENT_QUOTES, 'UTF-8') . '"/>' . $this->eol;
        }

        return $header;
    }

    /**
     * 🧾 The library's paths, then the corner markers.
     *
     * @return string
     */
    protected function paths(): string
    {
        $svg = parent::paths();
        foreach ($this->cuercodeFinders() as $finder) {
            foreach ($finder['shapes'] as $shape) {
                $svg .= $this->eol . qrFinderShapeSvg($shape, $finder['x'], $finder['y'], (string) $this->cuercodeToneColour((string) $shape['tone']));
            }
        }

        return $svg;
    }
}

/**
 * 📄 The PDF writer's page, with the curves FPDF itself lacks (rounded
 *    rectangles, circles and polygons; the published FPDF scripts' method),
 *    and PNG pictures placed straight from memory (#197 M1: FPDF otherwise
 *    reads pictures only from files, and a temporary file was left behind
 *    when PHP stopped part-way, for example out of memory).
 */
class CueRCodeFpdf extends \FPDF
{
    /** @var array<string, string> PNG pictures waiting to be read, by the name given to Image() (#197 M1). */
    private array $cuercodePngPictures = [];

    /** @var int Numbers the in-memory pictures, so each name is new. */
    private int $cuercodePngCount = 0;

    /**
     * 🖼️ Put a PNG picture, given as bytes, on the page (#197 M1). Nothing is
     *    written to disk: FPDF's own PNG reader is given an in-memory stream.
     *
     * @param string $png The PNG bytes
     * @param float  $x
     * @param float  $y
     * @param float  $w
     * @param float  $h
     * @return void
     */
    public function cuercodeImagePng(string $png, float $x, float $y, float $w, float $h): void
    {
        $this->cuercodePngCount = $this->cuercodePngCount + 1;
        $name = 'cuercode-picture-' . $this->cuercodePngCount;
        $this->cuercodePngPictures[$name] = $png;
        try {
            $this->Image($name, $x, $y, $w, $h, 'PNG');
        } finally {
            // 🧹 FPDF keeps its own parsed copy; the bytes are not needed again.
            unset($this->cuercodePngPictures[$name]);
        }
    }

    /**
     * 📥 FPDF's PNG reader, given an in-memory stream for a picture added by
     *    cuercodeImagePng(); any other name is read from its file as usual.
     *
     * @param string $file
     * @return array<string, mixed> FPDF's picture details
     */
    protected function _parsepng($file)
    {
        if (!is_string($file) || !array_key_exists($file, $this->cuercodePngPictures)) {
            return parent::_parsepng($file);
        }
        // @see https://www.php.net/manual/en/wrappers.php.php (php://memory)
        $stream = fopen('php://memory', 'r+b');
        if ($stream === false) {
            $this->Error('Could not hold the picture in memory');
        }
        try {
            fwrite($stream, $this->cuercodePngPictures[$file]);
            rewind($stream);

            return $this->_parsepngstream($stream, $file);
        } finally {
            fclose($stream);
        }
    }

    /**
     * ⬛ A filled rectangle with round corners (radius $r, user units).
     *
     * @param float $x
     * @param float $y
     * @param float $w
     * @param float $h
     * @param float $r
     * @return void
     */
    public function cuercodeRoundedRect(float $x, float $y, float $w, float $h, float $r): void
    {
        if ($r <= 0) {
            $this->Rect($x, $y, $w, $h, 'F');
            return;
        }
        $k   = $this->k;
        $hp  = $this->h;
        $arc = 4 / 3 * (M_SQRT2 - 1);
        $this->_out(sprintf('%.2F %.2F m', ($x + $r) * $k, ($hp - $y) * $k));
        $this->_out(sprintf('%.2F %.2F l', ($x + $w - $r) * $k, ($hp - $y) * $k));
        $this->cuercodeArc($x + $w - $r + $r * $arc, $y, $x + $w, $y + $r - $r * $arc, $x + $w, $y + $r);
        $this->_out(sprintf('%.2F %.2F l', ($x + $w) * $k, ($hp - ($y + $h - $r)) * $k));
        $this->cuercodeArc($x + $w, $y + $h - $r + $r * $arc, $x + $w - $r + $r * $arc, $y + $h, $x + $w - $r, $y + $h);
        $this->_out(sprintf('%.2F %.2F l', ($x + $r) * $k, ($hp - ($y + $h)) * $k));
        $this->cuercodeArc($x + $r - $r * $arc, $y + $h, $x, $y + $h - $r + $r * $arc, $x, $y + $h - $r);
        $this->_out(sprintf('%.2F %.2F l', $x * $k, ($hp - ($y + $r)) * $k));
        $this->cuercodeArc($x, $y + $r - $r * $arc, $x + $r - $r * $arc, $y, $x + $r, $y);
        $this->_out('f');
    }

    /**
     * ⚪ A filled circle (centre and radius, user units).
     *
     * @param float $cx
     * @param float $cy
     * @param float $r
     * @return void
     */
    public function cuercodeCircle(float $cx, float $cy, float $r): void
    {
        $this->cuercodeRoundedRect($cx - $r, $cy - $r, $r * 2, $r * 2, $r);
    }

    /**
     * 🔷 A filled polygon (points as x, y pairs, user units).
     *
     * @param array<int, float> $points
     * @return void
     */
    public function cuercodePolygon(array $points): void
    {
        $k  = $this->k;
        $hp = $this->h;
        $ops = '';
        for ($i = 0; $i < count($points); $i += 2) {
            $ops .= sprintf('%.2F %.2F', $points[$i] * $k, ($hp - $points[$i + 1]) * $k);
            if ($i === 0) {
                $ops .= ' m ';
            } else {
                $ops .= ' l ';
            }
        }
        $this->_out($ops . 'h f');
    }

    /**
     * ↪️ One Bezier quarter-arc segment (user units).
     *
     * @return void
     */
    protected function cuercodeArc(float $x1, float $y1, float $x2, float $y2, float $x3, float $y3): void
    {
        $hp = $this->h;
        $k  = $this->k;
        $this->_out(sprintf('%.2F %.2F %.2F %.2F %.2F %.2F c', $x1 * $k, ($hp - $y1) * $k, $x2 * $k, ($hp - $y2) * $k, $x3 * $k, ($hp - $y3) * $k));
    }
}

/**
 * 📄 PDF: the library's page and modules, then the solid corner markers
 *    once the last module has been drawn.
 */
class CueRCodeQRFpdf extends QRFpdf
{
    use CueRCodeFinderShapesCommon;

    /**
     * 📄 The page, with the curve methods.
     *
     * @return \FPDF
     */
    protected function initFPDF(): \FPDF
    {
        $fpdf = new CueRCodeFpdf('P', $this->options->fpdfMeasureUnit, $this->getOutputDimensions());
        $fpdf->AddPage();

        return $fpdf;
    }

    /**
     * 🖌️ One module as the library draws it - except that round or dotted
     *    modules are drawn as circles (#195 M3: the library's PDF writer
     *    draws every module as a square, so the PDF did not look like the
     *    preview); after the last one, the markers.
     *
     * @param int $x
     * @param int $y
     * @param int $M_TYPE
     * @return void
     */
    protected function module(int $x, int $y, int $M_TYPE): void
    {
        if ($this->drawCircularModules && $this->fpdf instanceof CueRCodeFpdf && !$this->matrix->checkTypeIn($x, $y, $this->keepAsSquare)) {
            if ($this->drawLightModules || $this->matrix->isDark($M_TYPE)) {
                $colour = $this->getModuleValue($M_TYPE);
                if ($colour !== null && $colour !== $this->prevColor) {
                    $this->fpdf->SetFillColor(...$colour);
                    $this->prevColor = $colour;
                }
                $scale = (float) $this->scale;
                $this->fpdf->cuercodeCircle(($x + 0.5) * $scale, ($y + 0.5) * $scale, $this->circleRadius * $scale);
            }
        } else {
            parent::module($x, $y, $M_TYPE);
        }

        $last = $this->matrix->getSize() - 1;
        if ($x !== $last || $y !== $last || !($this->fpdf instanceof CueRCodeFpdf)) {
            return;
        }

        $scale = (float) $this->scale;
        foreach ($this->cuercodeFinders() as $finder) {
            foreach ($finder['shapes'] as $shape) {
                $colour = $this->cuercodeToneColour((string) $shape['tone']);
                $this->fpdf->SetFillColor(...$colour);
                $sx = ($finder['x'] + (float) $shape['x']) * $scale;
                $sy = ($finder['y'] + (float) $shape['y']) * $scale;
                $sw = (float) $shape['w'] * $scale;
                $sh = (float) $shape['h'] * $scale;
                if ($shape['kind'] === 'circle') {
                    $this->fpdf->cuercodeCircle($sx + $sw / 2, $sy + $sh / 2, $sw / 2);
                } elseif ($shape['kind'] === 'diamond') {
                    $this->fpdf->cuercodePolygon([$sx + $sw / 2, $sy, $sx + $sw, $sy + $sh / 2, $sx + $sw / 2, $sy + $sh, $sx, $sy + $sh / 2]);
                } else {
                    $this->fpdf->cuercodeRoundedRect($sx, $sy, $sw, $sh, (float) $shape['r'] * $scale);
                }
            }
        }
        // 📌 The library remembers its last fill colour; forget it.
        $this->prevColor = null;
    }
}
