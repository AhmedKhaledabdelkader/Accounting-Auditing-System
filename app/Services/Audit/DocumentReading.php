<?php

namespace App\Services\Audit;

use App\Models\ClientFile;
use App\Models\DocumentRequest;
use App\Services\Portal\ArchiveSorter;
use App\Services\Portal\DocumentReviewer;
use App\Services\Statements\PriorPdf\Llm;
use App\Support\Llm\ToolCall;
use Illuminate\Support\Facades\Storage;

/**
 * 2026-12-28 (قراءة المستندات بالذكاء الاصطناعي): the office asks the AI to read a document now: one the client uploaded (again),
 * or one the office uploaded itself (DocumentReviewer reads only the client's). The same reading as DocumentReviewer: its
 * instructions and its tool (read from it, so the two never drift apart) and its cache (a file it already read costs nothing).
 * Then its pure checks (judge: the right document, the client's company, the year, still valid, signed) and the balances the
 * document shows against the trial balance (matchBooks). It only reads and keeps what it read on the file: it never accepts,
 * sends back or moves a request (the office decides).
 */
final class DocumentReading
{
    public const KINDS = ['pdf', 'jpg', 'jpeg', 'png', 'xlsx', 'xls', 'csv', 'docx', 'txt'];

    public function __construct(private Llm $llm, private DocumentReviewer $reviewer) {}

    public static function readable(ClientFile $file): bool
    {
        return in_array(strtolower(pathinfo($file->path, PATHINFO_EXTENSION)), self::KINDS, true);
    }

    /** Reads the file, keeps the result on it (client_files.review) and returns it. */
    public function read(ClientFile $file, string $by): array
    {
        $request = $file->documentRequest;
        if ($request === null) {
            throw new \DomainException(__('api_engagement.not_found.request'));
        }
        if (! self::readable($file)) {
            throw new \DomainException('unsupported');
        }
        $catalogue = DocumentRequest::where('company_id', $request->company_id)->where('year', $request->year)
            ->where(fn ($q) => $q->whereNull('paper')->orWhere('paper', '<>', ArchiveSorter::UNSORTED))->orderBy('position')
            ->get(['id', 'title', 'section'])->mapWithKeys(fn ($r) => [$r->id => "{$r->title} ({$r->section})"])->all();
        $path = Storage::disk('local')->path($file->path);
        $ext = strtolower(pathinfo($file->path, PATHINFO_EXTENSION));
        $bytes = null;
        $mime = null;
        $text = '';
        if ($ext === 'pdf') {
            $bytes = (string) file_get_contents($path);
        } elseif (in_array($ext, ['jpg', 'jpeg', 'png'], true)) {
            $bytes = (string) file_get_contents($path);
            $mime = $ext === 'png' ? 'image/png' : 'image/jpeg';
        } elseif (in_array($ext, ['xlsx', 'xls', 'csv'], true)) {
            $text = $this->reviewer->spreadsheetText($path);
        } elseif ($ext === 'docx') {
            $text = $this->reviewer->docxText($path);
        } else {
            $text = mb_substr((string) file_get_contents($path), 0, (int) config('portal.review_text_chars', 20000));
        }
        $tool = (new \ReflectionClassConstant(DocumentReviewer::class, 'TOOL'))->getValue();
        $rules = (new \ReflectionClassConstant(DocumentReviewer::class, 'RULES'))->getValue();
        $list = implode("\n", array_map(fn ($id, $t) => "[{$id}] {$t}", array_keys($catalogue), $catalogue));
        $who = $file->from_client ? 'The client uploaded' : 'The audit firm uploaded';
        $content = "{$who} this file «{$file->original_name}» to the request [{$request->id}] «{$request->title}». The financial year asked about: {$request->year}.\n"
            .($text !== '' ? "Its content, as text:\n{$text}\n" : '').'Describe it.';
        // The same cache key as DocumentReviewer (kind, variant): a client's file it read before is not paid for again.
        $answer = $this->llm->ask($path, 'client-doc', 0, DocumentReviewer::VERSION * 1000 + (crc32($list) % 997),
            fn () => new ToolCall([['text' => $rules."\n\nThe client's requests:\n{$list}"]], $tool, $content, 3000, false, $bytes, $mime));
        $read = DocumentReviewer::normalise($answer->input, array_keys($catalogue));
        $verdict = DocumentReviewer::judge($read, $request, $request->company, array_keys($catalogue)) + ['read' => $read];
        if ($read['balances'] !== [] && $request->company !== null) {
            $verdict['tb'] = DocumentReviewer::matchBooks($request, $read['balances']);
        }
        $old = is_array($file->review) ? $file->review : [];
        $keep = array_intersect_key($old, array_flip(['moved_from', 'superseded']));
        $file->update(['review' => $verdict + $keep + ['at' => now()->toIso8601String(), 'read_by' => $by, 'office_read' => true]]);

        return $file->fresh()->review;
    }
}
