<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Llm\ClassifierDriver;
use App\Support\Llm\ProviderException;
use App\Support\Llm\ToolCall;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 2026-12-09 (feature 7): the knowledge library's assistant. The front end sends the question and the library entries it
 * found for it (their code, title and our own summary, never a standard's text); the AI answers in Arabic from those
 * entries only, says which ones it used, and says plainly when they don't cover the question. It advises; it never
 * decides, signs or approves anything. Runs on the office's configured AI provider and budget (ai.budget).
 */
class AssistantController extends Controller
{
    private const TOOL = [
        'name' => 'submit_answer', 'description' => 'The answer to the auditor\'s question.', 'strict' => true,
        'schema' => ['type' => 'object', 'additionalProperties' => false, 'required' => ['answer', 'sources', 'covered'], 'properties' => [
            'answer' => ['type' => 'string'],
            'sources' => ['type' => 'array', 'items' => ['type' => 'string']],
            'covered' => ['type' => 'boolean'],
        ]],
    ];

    public function __construct(private ClassifierDriver $driver) {}

    public function ask(Request $request): JsonResponse
    {
        $data = $request->validate(['question' => ['required', 'string', 'min:3', 'max:1500'],
            'sources' => ['nullable', 'array', 'max:8'], 'sources.*.id' => ['required', 'string', 'max:60'], 'sources.*.code' => ['nullable', 'string', 'max:60'],
            'sources.*.title' => ['required', 'string', 'max:300'], 'sources.*.summary' => ['nullable', 'string', 'max:1500'],
            'sources.*.points' => ['nullable', 'array', 'max:8'], 'sources.*.points.*' => ['string', 'max:500']]);
        $lib = collect($data['sources'] ?? [])->map(fn ($s) => "[{$s['id']}] ".trim(($s['code'] ?? '').' '.$s['title']).': '.($s['summary'] ?? '')
            .(! empty($s['points']) ? ' — '.implode(' / ', $s['points']) : ''))->implode("\n");
        $system = 'You are a senior audit partner in Saudi Arabia helping auditors of a small or mid-size audit firm (ISA as adopted by SOCPA, IFRS and IFRS for SMEs as endorsed in the Kingdom, ZATCA zakat and tax). '
            .'Answer in clear Modern Standard Arabic, briefly (at most 180 words), practically: what the auditor should do or check. '
            .'Use ONLY the library entries below as your references and list the ids you relied on in sources. If they do not cover the question, set covered=false, say so in one sentence, and name the official reference to consult instead. '
            .'Never quote a standard\'s text, never invent a paragraph number, an article, a rate, a threshold or a date that is not in the entries. '
            .'You advise only: the auditor\'s professional judgment decides, and you never approve, sign or conclude on a file.'
            ."\n\nLibrary entries:\n".($lib !== '' ? $lib : '(none matched)');
        try {
            $answer = $this->driver->classify(new ToolCall([['text' => $system]], self::TOOL, $data['question'], 2000))->wait();
        } catch (ProviderException $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        } catch (\Throwable $e) {
            return response()->json(['message' => 'The assistant could not answer now. Try again.'], 502);
        }
        $in = $answer->input;
        if (trim((string) ($in['answer'] ?? '')) === '') {
            return response()->json(['message' => 'The assistant gave no answer. Try rephrasing the question.'], 502);
        }
        $ids = collect($data['sources'] ?? [])->pluck('id')->all();

        return response()->json(['answer' => trim($in['answer']), 'covered' => (bool) ($in['covered'] ?? false),
            'sources' => array_values(array_intersect(array_map('strval', (array) ($in['sources'] ?? [])), $ids))]);
    }
}
