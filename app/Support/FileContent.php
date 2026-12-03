<?php

namespace App\Support;

use Closure;
use Illuminate\Http\UploadedFile;

/**
 * An uploaded file is what its name says (BK-28): a check of its first bytes («magic bytes») against its extension, and
 * no empty file. A `.xlsx` must be a zip (Office Open XML), a `.pdf` start with %PDF, an image be that image. Kinds made of
 * text (csv, txt, xml, html) and the `.xls` an accounting system writes as XML or HTML are not checked by their bytes:
 * their reader decides (SpreadsheetFile).
 */
final class FileContent
{
    /** The first bytes of each binary kind; an extension with several kinds takes any of them. */
    private const SIGNATURES = [
        'xlsx' => ["PK\x03\x04"], 'xlsm' => ["PK\x03\x04"], 'ods' => ["PK\x03\x04"], 'docx' => ["PK\x03\x04"], 'zip' => ["PK\x03\x04", "PK\x05\x06"],
        'doc' => ["\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1"],
        'pdf' => ['%PDF-'],
        'png' => ["\x89PNG\r\n\x1A\n"], 'jpg' => ["\xFF\xD8\xFF"], 'jpeg' => ["\xFF\xD8\xFF"],
        'rar' => ["Rar!\x1A\x07"], '7z' => ["7z\xBC\xAF\x27\x1C"], 'gz' => ["\x1F\x8B"], 'tgz' => ["\x1F\x8B"],
    ];

    /** An `.xls` is Excel 97–2003 (OLE), or the XML or HTML an accounting system exports under that name, or text. */
    private const XLS = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";

    /** The validation rule: not empty, and the content of the kind its extension says. */
    public static function rule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) {
            if ($value instanceof UploadedFile && ($error = self::problem($value)) !== null) {
                $fail($error);
            }
        };
    }

    /** What is wrong with the file (a message in the request's language), or null. */
    public static function problem(UploadedFile $file): ?string
    {
        $path = (string) $file->getRealPath();
        $size = $path !== '' && is_file($path) ? filesize($path) : 0;
        $head = $size > 0 ? (string) file_get_contents($path, false, null, 0, 16) : '';
        if ($size === 0 || trim($head) === '' && trim((string) file_get_contents($path, false, null, 0, 4096)) === '') {
            return __('validation.file_empty');
        }
        $ext = strtolower($file->getClientOriginalExtension());
        $signatures = self::SIGNATURES[$ext] ?? null;
        if ($signatures !== null && ! self::startsWithAny($head, $signatures)) {
            return __('validation.file_content_mismatch', ['type' => $ext]);
        }
        // A binary `.xls` must be Excel's; one that is text is XML, HTML or CSV, read by its content.
        if ($ext === 'xls' && ! str_starts_with($head, self::XLS) && ! self::isText($path)) {
            return __('validation.file_content_mismatch', ['type' => $ext]);
        }

        return null;
    }

    private static function startsWithAny(string $head, array $signatures): bool
    {
        foreach ($signatures as $s) {
            if (str_starts_with($head, $s)) {
                return true;
            }
        }

        return false;
    }

    /** Text (UTF-8, UTF-16 with its mark, or a single-byte code page): no NUL byte in its start, or a UTF-16 mark. */
    private static function isText(string $path): bool
    {
        $start = (string) file_get_contents($path, false, null, 0, 4096);

        return str_starts_with($start, "\xFF\xFE") || str_starts_with($start, "\xFE\xFF") || ! str_contains($start, "\0");
    }
}
