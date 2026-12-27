<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Certificate;
use Illuminate\Support\Facades\Storage;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

class CertificatePdfService
{
    public function generateAndStore(Certificate $certificate): void
    {
        $certificate->loadMissing(['user', 'certification']);

        $html = view('certificates.pdf', [
            'certificate' => $certificate,
        ])->render();

        $mpdf = new Mpdf([
            'mode' => 'ja',
            'format' => 'A4-L',
            'margin_left' => 12,
            'margin_right' => 12,
            'margin_top' => 12,
            'margin_bottom' => 12,
            'tempDir' => storage_path('app/mpdf-temp'),
        ]);

        $mpdf->WriteHTML($html);
        $binary = $mpdf->Output('', Destination::STRING_RETURN);

        Storage::disk('private')->put($certificate->pdf_path, $binary);
    }
}
