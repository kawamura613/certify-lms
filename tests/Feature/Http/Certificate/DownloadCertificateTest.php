<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Certificate;

use App\Models\Certificate;
use App\Models\Certification;
use App\Models\CertificationCoachAssignment;
use App\Models\Enrollment;
use App\Models\User;
use App\Services\CertificatePdfService;
use App\UseCases\Certificate\IssueAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class DownloadCertificateTest extends TestCase
{
    use RefreshDatabase;

    public function test_issue_action_generates_and_stores_pdf_in_private_disk(): void
    {
        Storage::fake('private');

        $student = User::factory()->student()->inProgress()->create(['name' => '修了 太郎']);
        $cert = Certification::factory()->published()->create(['name' => '応用情報技術者']);
        $enrollment = Enrollment::factory()->passed()->create([
            'user_id' => $student->id,
            'certification_id' => $cert->id,
            'passed_at' => now(),
        ]);

        $certificate = app(IssueAction::class)($enrollment);

        $this->assertNotNull($certificate->pdf_path);
        Storage::disk('private')->assertExists($certificate->pdf_path);
        $content = Storage::disk('private')->get($certificate->pdf_path);
        $this->assertStringStartsWith('%PDF-', $content);
    }

    public function test_issue_action_rolls_back_certificate_when_pdf_generation_fails(): void
    {
        $mock = Mockery::mock(CertificatePdfService::class);
        $mock->shouldReceive('generateAndStore')
            ->once()
            ->andThrow(new RuntimeException('PDF rendering failed'));
        $this->app->instance(CertificatePdfService::class, $mock);

        $student = User::factory()->student()->inProgress()->create();
        $cert = Certification::factory()->published()->create();
        $enrollment = Enrollment::factory()->passed()->create([
            'user_id' => $student->id,
            'certification_id' => $cert->id,
            'passed_at' => now(),
        ]);

        $this->expectException(RuntimeException::class);

        try {
            app(IssueAction::class)($enrollment);
        } finally {
            $this->assertDatabaseCount('certificates', 0);
        }
    }

    public function test_download_authorization_by_role_and_status(): void
    {
        Storage::fake('private');

        $admin = User::factory()->admin()->inProgress()->create();
        $assignedCoach = User::factory()->coach()->inProgress()->create();
        $unassignedCoach = User::factory()->coach()->inProgress()->create();
        $ownerStudent = User::factory()->student()->graduated()->create();
        $otherStudent = User::factory()->student()->inProgress()->create();

        $cert = Certification::factory()->published()->create();
        CertificationCoachAssignment::create([
            'id' => (string) Str::ulid(),
            'certification_id' => $cert->id,
            'user_id' => $assignedCoach->id,
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
        ]);

        $enrollment = Enrollment::factory()->passed()->create([
            'user_id' => $ownerStudent->id,
            'certification_id' => $cert->id,
            'passed_at' => now(),
        ]);

        $certificate = Certificate::factory()->forEnrollment($enrollment)->create([
            'pdf_path' => 'certificates/test-cert.pdf',
            'issued_at' => now(),
        ]);
        Storage::disk('private')->put('certificates/test-cert.pdf', '%PDF-1.4 dummy');

        // 卒業済(退会前)の本人受講生はダウンロード可
        $resOwner = $this->actingAs($ownerStudent)->get(route('certificates.download', $certificate));
        $resOwner->assertOk();
        $resOwner->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('attachment', (string) $resOwner->headers->get('Content-Disposition'));

        // 担当コーチはダウンロード可
        $this->actingAs($assignedCoach)
            ->get(route('certificates.download', $certificate))
            ->assertOk();

        // 管理者はダウンロード可
        $this->actingAs($admin)
            ->get(route('certificates.download', $certificate))
            ->assertOk();

        // 担当外コーチ・他受講生は 403
        $this->actingAs($unassignedCoach)
            ->get(route('certificates.download', $certificate))
            ->assertForbidden();

        $this->actingAs($otherStudent)
            ->get(route('certificates.download', $certificate))
            ->assertForbidden();
    }

    public function test_download_returns_404_when_pdf_file_is_missing(): void
    {
        Storage::fake('private');

        $admin = User::factory()->admin()->inProgress()->create();
        $certificate = Certificate::factory()->create([
            'pdf_path' => 'certificates/non-existent.pdf',
        ]);

        $this->actingAs($admin)
            ->get(route('certificates.download', $certificate))
            ->assertNotFound();
    }
}
