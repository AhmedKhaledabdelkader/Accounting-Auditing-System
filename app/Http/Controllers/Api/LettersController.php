<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\ClientYear;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Portal\LettersController as Page;
use App\Models\DocumentRequest;
use App\Models\Office;
use App\Services\Documents\EngagementFacts;
use App\Services\Documents\Letters;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The office's statutory letters and forms (الخطابات النظامية) filled for a client's year over the API (config/letters.php):
 * the catalogue (which apply, how many parties each is filled for), one letter as Word (a confirmation a page per party),
 * all those that apply as one ZIP (a folder per group), and the letter a document request carries.
 */
class LettersController extends Controller
{
    use ClientYear;

    public function __construct(private readonly Letters $letters) {}

    public function index(Request $request, string $id): JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $date = $this->date($request);
        $facts = new EngagementFacts($company, $year = $this->yearOf($request, $company));
        $profile = ($company->office ?? Office::find($company->office_id))?->profile ?? [];

        return response()->json(['year' => $year, 'date' => $date->toDateString(), 'groups' => array_values((array) config('letters.groups')),
            'letters' => array_values($this->letters->catalogue($facts)), 'has_trial_balance' => $facts->built() !== null,
            'profile_missing' => empty($profile['license']) || empty($profile['address'])]);
    }

    public function download(Request $request, string $id, string $letter): Response|JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        if (config("letters.letters.{$letter}") === null) {
            return $this->notFound(__('api_engagement.not_found.letter'));
        }
        $date = $this->date($request);
        $facts = new EngagementFacts($company, $this->yearOf($request, $company));

        return $this->docx($this->letters->build($facts, $letter, $date), $this->letters->fileName($facts, $letter));
    }

    public function zip(Request $request, string $id): Response|JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $date = $this->date($request);
        $facts = new EngagementFacts($company, $year = $this->yearOf($request, $company));
        $name = 'الخطابات النظامية - '.$company->name_ar.' - '.$year.'.zip';

        return response($this->letters->zip($facts, null, $date), 200, ['Content-Type' => 'application/zip',
            'Content-Disposition' => Page::disposition(str_replace(['/', chr(92), ':', '*', '?', '"', '<', '>', '|'], '-', $name))]);
    }

    /** The letter a document request carries (`letter`), filled for the request's year. */
    public function requestLetter(Request $request, string $id, int $documentRequest): Response|JsonResponse
    {
        if (($company = $this->company($id)) === null) {
            return $this->notFound();
        }
        $r = DocumentRequest::find($documentRequest);
        $key = (string) ($r?->letter ?? '');
        if ($r === null || $r->company_id !== $company->id || $key === '' || config("letters.letters.{$key}") === null) {
            return $this->notFound(__('api_engagement.not_found.request_letter'));
        }
        $facts = new EngagementFacts($company, (int) ($r->year ?: $r->period_end?->year ?: $company->periodYear()));

        return $this->docx($this->letters->build($facts, $key), $this->letters->fileName($facts, $key));
    }

    /** The letters' date (validated): the one asked for, else today. */
    private function date(Request $request): CarbonImmutable
    {
        $d = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']])['date'] ?? null;

        return $d ? CarbonImmutable::createFromFormat('!Y-m-d', $d) : CarbonImmutable::today();
    }

    private function docx(string $bytes, string $name): Response
    {
        return response($bytes, 200, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Content-Disposition' => Page::disposition($name)]);
    }
}
