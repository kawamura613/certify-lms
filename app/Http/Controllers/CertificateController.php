<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Certificate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CertificateController extends Controller
{
    public function download(Certificate $certificate): StreamedResponse
    {
        $this->authorize('download', $certificate);

        abort_unless(
            $certificate->pdf_path !== null && Storage::disk('private')->exists($certificate->pdf_path),
            404,
            '修了証ファイルが見つかりません。',
        );

        $filename = 'certificate-'.$certificate->id.'.pdf';

        return Storage::disk('private')->download($certificate->pdf_path, $filename, [
            'Content-Type' => 'application/pdf',
        ]);
    }
}
