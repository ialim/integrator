<?php

namespace Database\Factories\Catalogue;

use App\Modules\Catalogue\Actions\AddSupplierPaper;
use App\Modules\Catalogue\Actions\CompleteSupplierPaper;
use App\Modules\Catalogue\Models\SupplierPaper;
use App\Modules\Catalogue\Papers\CheckSupplierPaper;
use App\Modules\Catalogue\Papers\PaperDates;
use App\Modules\Catalogue\Papers\PaperType;
use App\Modules\Shared\Contracts\Clock;
use App\Modules\Shared\Models\Upload;
use App\Modules\Shared\Support\Id;
use App\Modules\Staff\Models\StaffMember;
use Carbon\CarbonImmutable;
use Database\Factories\ActionFactory;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;

/**
 * Papers on a Supplier's file, each uploaded through the Catalogue Actions
 * and object storage as a browser would and then checked. Needs storage
 * configured. The PDFs say they are test papers.
 */
final class SupplierPapersOnFile
{
    public const FILE_NAME = 'test-paper.pdf';

    /** The papers approval needs at first: the signed agreement, CAC and TIN certificates. */
    public static function required(StaffMember $actor, string $supplierId): void
    {
        foreach ([PaperType::Agreement, PaperType::Cac, PaperType::Tin] as $type) {
            self::add($actor, $supplierId, $type);
        }
    }

    /**
     * One paper, valid today unless $details say otherwise: its id.
     *
     * @param  array<string, string>  $details
     */
    public static function add(StaffMember $actor, string $supplierId, PaperType $type, array $details = [], ?string $bytes = null): string
    {
        ActionFactory::assertAvailable();
        $bytes ??= self::pdf($type->label());
        $today = CarbonImmutable::parse(PaperDates::current(app(Clock::class)));
        $intent = app(AddSupplierPaper::class)->handle($actor, $supplierId, Id::generate(), self::FILE_NAME, strlen($bytes), [
            'type' => $type->value,
            ...($type->needsName() ? ['name' => 'Northgate'] : []),
            ...($type->needsSignedDate() ? ['signed_on' => $today->subDays(30)->toDateString()] : []),
            ...($type->needsExpiry() ? ['expires_on' => $today->addYear()->toDateString()] : []),
            ...$details,
        ]);
        $upload = Upload::query()->findOrFail(SupplierPaper::query()->findOrFail($intent->paperId)->upload_id);
        $disk = Storage::disk('s3');
        assert($disk instanceof AwsS3V3Adapter);

        foreach (str_split($bytes, $intent->partBytes) as $i => $part) {
            $disk->getClient()->uploadPart([
                'Bucket' => config('filesystems.disks.s3.bucket'),
                'Key' => $upload->storage_key,
                'UploadId' => $upload->multipart_id,
                'PartNumber' => $i + 1,
                'Body' => $part,
            ]);
        }

        app(CompleteSupplierPaper::class)->handle($actor, $supplierId, $intent->paperId);
        CheckSupplierPaper::dispatchSync($upload->id);

        return $intent->paperId;
    }

    /** A small, whole PDF of one page that says $title. */
    public static function pdf(string $title): string
    {
        $text = 'BT /F1 18 Tf 72 720 Td ('.preg_replace('/[^A-Za-z0-9 .,-]/', '', $title).', test paper) Tj ET';
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            '<< /Length '.strlen($text)." >>\nstream\n{$text}\nendstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];
        $pdf = "%PDF-1.7\n";
        $places = [];

        foreach ($objects as $i => $object) {
            $places[] = sprintf("%010d 00000 n \n", strlen($pdf));
            $pdf .= ($i + 1)." 0 obj\n{$object}\nendobj\n";
        }

        $table = strlen($pdf);

        return $pdf."xref\n0 6\n0000000000 65535 f \n".implode('', $places)."trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n{$table}\n%%EOF\n";
    }
}
