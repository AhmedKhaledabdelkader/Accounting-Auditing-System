<?php

namespace App\Support\Llm;

/**
 * The configured provider and its model, as recorded on runs and imports (config only: the driver is the binding's).
 * Reading last year's statements from a PDF may use a provider and model of its own (financial_statements.prior_pdf:
 * PRIOR_PDF_PROVIDER / PRIOR_PDF_MODEL): while it runs (during()), name() and model() say that one, so the driver, the
 * answers' cache, the AI budget and the cost all follow it.
 */
final class Provider
{
    /** @var ?array{0: string, 1: ?string} */
    private static ?array $using = null;

    public static function name(): string
    {
        return self::$using[0] ?? (string) config('classification.provider');
    }

    public static function model(): ?string
    {
        return self::$using[1] ?? config('classification.providers.'.self::name().'.model');
    }

    /**
     * The provider and model that read last year's statements from a PDF: their own when set, else the classifier's.
     *
     * @return array{0: string, 1: ?string}
     */
    public static function statementsPdf(): array
    {
        $name = trim((string) config('financial_statements.prior_pdf.provider')) ?: (self::$using[0] ?? (string) config('classification.provider'));
        $model = trim((string) config('financial_statements.prior_pdf.model')) ?: config("classification.providers.{$name}.model");

        return [$name, $model];
    }

    /** $fn run with this provider and model in use. */
    public static function during(array $use, callable $fn): mixed
    {
        $was = self::$using;
        self::$using = [$use[0], $use[1] ?? null];
        try {
            return $fn();
        } finally {
            self::$using = $was;
        }
    }
}
