<?php

namespace Modules\Core\Services;

use Milon\Barcode\DNS1D;
use Milon\Barcode\DNS2D;
use PDF;

class PdfService
{
    protected DNS1D $barcode;

    protected DNS2D $qrCode;

    public function __construct()
    {
        $this->barcode = new DNS1D;
        $this->qrCode = new DNS2D;
    }

    /**
     * الباركود بـ HTML. الرمز هو ما يُطبع فعلاً (باركود الصنف او رقمه: Product::label_code)؛
     * بلا رمز صالح لا يُطبع شيء، ولا يُخترع رقم عشوائي.
     */
    public function generateBarcode(?string $code, string $type = 'C128', int $width = 4, int $height = 50): string
    {
        $code = $this->sanitizeBarcode($code);

        if ($code === '') {
            return '';
        }

        try {
            return $this->barcode->getBarcodeHTML($code, $type, $width, $height);
        } catch (\Exception $e) {
            return '';
        }
    }

    public function generateBarcodeSvg(?string $code, string $type = 'C128', int $width = 2, int $height = 50): string
    {
        $code = $this->sanitizeBarcode($code);

        if ($code === '') {
            return '';
        }

        try {
            return $this->barcode->getBarcodeSVG($code, $type, $width, $height);
        } catch (\Exception $e) {
            return '';
        }
    }

    public function generateBarcodePng(?string $code, string $type = 'C128', int $width = 2, int $height = 50): string
    {
        $code = $this->sanitizeBarcode($code);

        if ($code === '') {
            return '';
        }

        try {
            return 'data:image/png;base64,'.base64_encode($this->barcode->getBarcodePNG($code, $type, $width, $height));
        } catch (\Exception $e) {
            return '';
        }
    }

    public function generateBarcodeForPdf(?string $code, string $type = 'C128', int $width = 2, int $height = 50): string
    {
        // استخدام SVG أولاً لأنه يعطي جودة أفضل
        $svg = $this->generateBarcodeSvg($code, $type, $width, $height);

        if (! empty($svg)) {
            return '<div style="display: inline-block;">'.$svg.'</div>';
        }

        // إذا فشل SVG، استخدم PNG
        $png = $this->generateBarcodePng($code, $type, $width, $height);

        return $png === '' ? '' : '<img src="'.$png.'" style="height: '.$height.'px;" />';
    }

    /**
     * يبقي ما يقبله Code128 من الرمز (حروف لاتينية وارقام وشرطة). قد يعود فارغاً.
     */
    private function sanitizeBarcode(?string $code): string
    {
        return (string) preg_replace('/[^A-Za-z0-9\-]/', '', (string) $code);
    }

    public function generateQrCode(string $data, int $size = 5): string
    {
        return $this->qrCode->getBarcodeHTML($data, 'QRCODE', $size, $size);
    }

    public function generatePdf(string $view, array $data, string $filename = 'file.pdf', array $options = [])
    {
        $pdfContent = PDF::loadView($view, $data, [], $options)->output();

        return response()->streamDownload(function () use ($pdfContent) {

            if (ob_get_length()) {
                ob_end_clean();
            }

            echo $pdfContent;

        }, $filename, [
            'Content-Type' => 'application/pdf',
        ]);
    }

    public function downloadPdf(string $view, array $data, string $filename = 'file.pdf', array $config = [])
    {
        //        return PDF::loadView($view, $data, [], $config)->download($filename);
        return $this->generatePdf($view, $data, $filename, $config);
    }

    public function getPdfContent(string $view, array $data, array $config = []): string
    {
        return PDF::loadView($view, $data, [], $config)->output();
    }

    /**
     * Stream PDF
     */
    public function streamPdf(string $view, array $data, string $filename = 'file.pdf', array $config = [])
    {
        return PDF::loadView($view, $data, [], $config + self::DOCUMENT_CONFIG)->stream($filename);
    }

    /**
     * رأس الصفحة في قالب المطبوعات (core::pdf.document) يطول بعدد البيانات وطول قيمها،
     * فيقيس mPDF ارتفاعه ويبدأ المحتوى تحته؛ هامش الصفحة في القالب حدّ ادنى فقط.
     * ملفات بلا رأس صفحة (الملصقات) لا يؤثر فيها.
     */
    private const DOCUMENT_CONFIG = [
        'setAutoTopMargin' => 'stretch',
        'autoMarginPadding' => 4,
    ];

    public function generateDirectPdf(string $view, array $data, string $filename, array $customPaperSize, string $orientation = 'P')
    {
        $config = [
            'format' => $customPaperSize,
            'orientation' => $orientation,
            'margin_left' => 2,
            'margin_right' => 2,
            'margin_top' => 2,
            'margin_bottom' => 0,
            'font_data' => [
                'tajawal' => [],
            ],
        ];

        return PDF::loadView($view, $data, [], $config)->stream($filename);
    }
}
