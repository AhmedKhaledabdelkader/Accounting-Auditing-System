<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Portal\LettersController;
use App\Models\Office;
use App\Services\Documents\OfficeTemplates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The signed-in user's office's own documents (2026-12-27): its Word / Excel templates in place of the platform's (statutory
 * letters, the auditor's report, the financial statements), dropped on the page, checked to keep every marker the system
 * fills, and its own wording of the auditor's report (Arabic and English) and the representation letter.
 */
class OfficeTemplatesController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        if (($office = $this->office($request)) === null) {
            return $this->noOffice();
        }

        return response()->json($this->state($office));
    }

    /** The platform's template (to edit in Word) or the office's own. */
    public function download(Request $request, string $slug): Response|JsonResponse
    {
        if (($office = $this->office($request)) === null) {
            return $this->noOffice();
        }
        $t = OfficeTemplates::catalogue()[$slug] ?? null;
        if ($t === null) {
            return response()->json(['message' => 'هذا النموذج غير موجود.'], 404);
        }
        $own = OfficeTemplates::storedPath($office->id, $slug);
        $path = $request->query('which') === 'current' && $own && is_file($own) ? $own : resource_path($t['path']);
        $type = $t['ext'] === 'xlsx' ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
        $name = trim(preg_replace('/[\\\\\/:*?"<>|]+/u', '-', $t['label'])).($path === $own ? ' - نموذج المكتب' : ' - النموذج الأساسي').'.'.$t['ext'];

        return response((string) file_get_contents($path), 200, ['Content-Type' => $type, 'Content-Disposition' => LettersController::disposition($name)]);
    }

    public function upload(Request $request, string $slug): JsonResponse
    {
        if (($office = $this->office($request)) === null) {
            return $this->noOffice();
        }
        $t = OfficeTemplates::catalogue()[$slug] ?? null;
        if ($t === null) {
            return response()->json(['message' => 'هذا النموذج غير موجود.'], 404);
        }
        $request->validate(['file' => ['required', 'file', 'max:10240']]);
        $file = $request->file('file');
        if (strtolower((string) $file->getClientOriginalExtension()) !== $t['ext']) {
            throw ValidationException::withMessages(['file' => $t['ext'] === 'xlsx' ? 'يجب أن يكون الملف Excel بامتداد ‎.xlsx.' : 'يجب أن يكون الملف Word بامتداد ‎.docx.']);
        }
        try {
            $missing = OfficeTemplates::missingMarkers($slug, $file->getRealPath());
        } catch (Throwable) {
            throw ValidationException::withMessages(['file' => 'تعذّرت قراءة الملف. احفظه من Word أو Excel بالصيغة الحديثة ثم ارفعه مرة أخرى.']);
        }
        if ($missing !== []) {
            return response()->json([
                'message' => 'الملف ينقصه بعض الحقول التي يملؤها البرنامج، فلم يُعتمد. انسخها من النموذج الأساسي كما هي.',
                'errors' => ['file' => ['ينقص: '.implode('، ', array_slice($missing, 0, 25)).(count($missing) > 25 ? ' …' : '')]],
                'missing' => $missing,
            ], 422);
        }
        $dest = OfficeTemplates::storedPath($office->id, $slug);
        @mkdir(dirname($dest), 0775, true);
        if (! copy($file->getRealPath(), $dest)) {
            return response()->json(['message' => 'تعذّر حفظ الملف. حاول مرة أخرى.'], 500);
        }
        $profile = (array) ($office->profile ?? []);
        $profile['templates'][$slug] = ['name' => $file->getClientOriginalName(), 'size' => $file->getSize(), 'at' => now()->toIso8601String(), 'by' => (string) $request->user()->name];
        $office->profile = $profile;
        $office->save();

        return response()->json($this->state($office));
    }

    /** Back to the platform's template. */
    public function remove(Request $request, string $slug): JsonResponse
    {
        if (($office = $this->office($request)) === null) {
            return $this->noOffice();
        }
        $own = OfficeTemplates::storedPath($office->id, $slug);
        if ($own && is_file($own)) {
            @unlink($own);
        }
        $profile = (array) ($office->profile ?? []);
        unset($profile['templates'][$slug]);
        $office->profile = $profile;
        $office->save();

        return response()->json($this->state($office));
    }

    /** One paragraph of the office's wording (null or empty: back to the platform's). */
    public function saveText(Request $request): JsonResponse
    {
        if (($office = $this->office($request)) === null) {
            return $this->noOffice();
        }
        $d = $request->validate([
            'file' => ['required', 'string', 'in:'.implode(',', array_keys(OfficeTemplates::TEXTS))],
            'key' => ['required', 'string', 'max:80'],
            'text' => ['nullable', 'string', 'max:6000'],
        ]);
        if (! isset(OfficeTemplates::TEXTS[$d['file']][$d['key']])) {
            throw ValidationException::withMessages(['key' => 'هذه الفقرة لا تُعدَّل.']);
        }
        $text = trim((string) ($d['text'] ?? ''));
        $default = (string) data_get(self::defaults($d['file']), $d['key'], '');
        if ($text !== '' && ($missing = OfficeTemplates::missingPlaceholders($default, $text)) !== []) {
            throw ValidationException::withMessages(['text' => 'احتفظ بالحقول التي يملؤها البرنامج كما هي: '.implode('، ', $missing)]);
        }
        $profile = (array) ($office->profile ?? []);
        if ($text === '' || $text === $default) {
            unset($profile['report_texts'][$d['file']][$d['key']]);
        } else {
            $profile['report_texts'][$d['file']][$d['key']] = $text;
        }
        $office->profile = $profile;
        $office->save();

        return response()->json($this->state($office));
    }

    private function state(Office $office): array
    {
        $profile = (array) ($office->profile ?? []);
        $meta = (array) ($profile['templates'] ?? []);
        $templates = [];
        foreach (OfficeTemplates::catalogue() as $slug => $t) {
            $own = OfficeTemplates::storedPath($office->id, $slug);
            $templates[] = ['slug' => $slug, 'label' => $t['label'], 'group' => $t['group'], 'ext' => $t['ext'],
                'custom' => $own !== null && is_file($own) ? ((array) ($meta[$slug] ?? []) + ['name' => null, 'size' => null, 'at' => null, 'by' => null]) : null,
                'markers' => count(OfficeTemplates::markers(resource_path($t['path']), $t['ext']))];
        }
        $texts = [];
        foreach (OfficeTemplates::TEXTS as $file => $keys) {
            $defaults = self::defaults($file);
            foreach ($keys as $key => $label) {
                $default = (string) data_get($defaults, $key, '');
                preg_match_all('/:[a-z_]+/', $default, $m);
                $texts[] = ['file' => $file, 'key' => $key, 'label' => $label, 'default' => $default,
                    'text' => $profile['report_texts'][$file][$key] ?? null, 'placeholders' => array_values(array_unique($m[0]))];
            }
        }

        return ['templates' => $templates, 'texts' => $texts];
    }

    /** The platform's wording as shipped (not this request's config, which may carry the office's). */
    private static function defaults(string $file): array
    {
        static $cache = [];

        return $cache[$file] ??= (array) require config_path("{$file}.php");
    }

    private function office(Request $request): ?Office
    {
        $id = $request->user()?->office_id;

        return $id ? Office::find($id) : null;
    }

    private function noOffice(): JsonResponse
    {
        return response()->json(['message' => 'هذا الحساب غير مرتبط بمكتب.'], 404);
    }
}
