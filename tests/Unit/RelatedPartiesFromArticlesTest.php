<?php

namespace Tests\Unit;

use App\Services\Statements\NotesBuilder;
use App\Services\Statements\PriorPdf\Partners;
use Tests\TestCase;

/** 2026-12-06 (مصنع الجزيرة): the related parties' relationship from the articles of association; one person, not one family. */
class RelatedPartiesFromArticlesTest extends TestCase
{
    public function test_one_person_is_told_by_the_first_name_not_the_family_name(): void
    {
        $this->assertTrue(Partners::samePerson('السيدة /نوره شلوان العتيبي', 'السيد / نورة شلوان ناصر العتيبي'));
        $this->assertTrue(Partners::samePerson('السيدة / منى الدريس', 'السيدة / منى محمد ادريس الدريس'));
        $this->assertTrue(Partners::samePerson('الشريك ماجد شلوان العتيبي', 'ماجد شلوان ناصر العتيبي'));
        $this->assertFalse(Partners::samePerson('السيدة /نوره شلوان العتيبي', 'سلف أ/ ماجد شلوان العتيبي'));
        $this->assertFalse(Partners::samePerson('سارة شلوان العتيبي', 'نورة شلوان العتيبي'));
    }

    public function test_a_party_the_articles_list_is_a_partner_with_a_current_account_and_no_other_is_guessed(): void
    {
        $articles = [['name' => 'السيد / نورة شلوان ناصر العتيبي', 'shares' => 535, 'share_value' => 150]];
        $out = NotesBuilder::partiesFromArticles([
            ['name' => 'السيدة /نوره شلوان العتيبي', 'relationship' => null, 'nature' => null],
            ['name' => 'شركة الواحة', 'relationship' => 'شركة شقيقة', 'nature' => null],
            ['name' => 'سلف أ/ ماجد شلوان العتيبي', 'relationship' => null, 'nature' => null],
        ], $articles);

        $this->assertSame([['شريك', 'حساب جاري'], ['شركة شقيقة', null], [null, null]], array_map(fn ($p) => [$p['relationship'], $p['nature']], $out));
    }
}
