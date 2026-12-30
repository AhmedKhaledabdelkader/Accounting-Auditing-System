<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\DocumentRequest;
use App\Services\Documents\EngagementFacts;
use App\Services\Documents\Letters;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * The office's statutory letters and forms (الخطابات النظامية) filled for a client's year: the page lists them by when they
 * are used, each downloads as Word (confirmations a page per party), all of them as one ZIP; a document request that carries
 * a letter downloads it filled for the office and for the client in their portal.
 */
class LettersController extends Controller
{
    public function __construct(private readonly Letters $letters) {}

    public function show(Request $request, Company $company): View
    {
        $year = FindingsController::year($request, $company);
        $facts = new EngagementFacts($company, $year);
        $profile = ($company->office ?? \App\Models\Office::find($company->office_id))?->profile ?? [];

        return view('portal.file.letters', ['company' => $company, 'active' => 'letters', 'year' => $year,
            'letters' => collect($this->letters->catalogue($facts))->groupBy('group'), 'date' => $this->date($request),
            'hasTrialBalance' => $facts->built() !== null,
            'profileMissing' => empty($profile['license']) || empty($profile['address'])]);
    }

    public function download(Request $request, Company $company, string $letter): Response
    {
        abort_unless(config("letters.letters.{$letter}") !== null, 404);
        $facts = new EngagementFacts($company, FindingsController::year($request, $company));

        return $this->docx($this->letters->build($facts, $letter, $this->date($request)), $this->letters->fileName($facts, $letter));
    }

    public function zip(Request $request, Company $company): Response
    {
        $facts = new EngagementFacts($company, $year = FindingsController::year($request, $company));
        $name = 'الخطابات النظامية - '.$company->name_ar.' - '.$year.'.zip';

        return response($this->letters->zip($facts, null, $this->date($request)), 200, ['Content-Type' => 'application/zip',
            'Content-Disposition' => self::disposition(preg_replace('/[\\\\\/:*?"<>|]+/u', '-', $name))]);
    }

    /** The letter a request carries, filled for the request's year (the office's side). */
    public function requestLetter(Request $request, Company $company, DocumentRequest $documentRequest): Response
    {
        abort_unless($documentRequest->company_id === $company->id, 404);

        return $this->ofRequest($company, $documentRequest);
    }

    /** The same, from the client's portal: their own company's request only. */
    public function portalLetter(Request $request, DocumentRequest $documentRequest): Response
    {
        $company = $request->user()->company;
        abort_unless($company && $documentRequest->company_id === $company->id, 404);

        return $this->ofRequest($company, $documentRequest);
    }

    private function ofRequest(Company $company, DocumentRequest $documentRequest): Response
    {
        $key = (string) $documentRequest->letter;
        abort_unless($key !== '' && config("letters.letters.{$key}") !== null, 404);
        $year = (int) ($documentRequest->year ?: $documentRequest->period_end?->year ?: $company->periodYear());
        $facts = new EngagementFacts($company, $year);

        return $this->docx($this->letters->build($facts, $key), $this->letters->fileName($facts, $key));
    }

    /** The letters' date: the one asked for (yyyy-mm-dd), else today. */
    private function date(Request $request): CarbonImmutable
    {
        $d = (string) $request->query('date', '');

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? CarbonImmutable::createFromFormat('!Y-m-d', $d) : CarbonImmutable::today();
    }

    private function docx(string $bytes, string $name): Response
    {
        return response($bytes, 200, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Content-Disposition' => self::disposition($name)]);
    }

    /** An attachment header with the Arabic name (RFC 6266) and an ASCII fallback. */
    public static function disposition(string $name): string
    {
        $ext = pathinfo($name, PATHINFO_EXTENSION);

        return 'attachment; filename="document.'.$ext.'"; filename*=UTF-8\'\''.rawurlencode($name);
    }
}
