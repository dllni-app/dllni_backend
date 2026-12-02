<?php

declare(strict_types=1);

namespace Modules\User\Services;

use InvalidArgumentException;

/**
 * Conservative Arabic search-key normalization. Never changes stored
 * restaurant/product names; only compares normalized query projections.
 */
final class RestaurantFoodSearchNormalizer
{
    /** @return array<string, string> */
    private static function replacements(): array
    {
        return [
            'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا',
            'ى' => 'ي', 'ة' => 'ه', 'ؤ' => 'و', 'ئ' => 'ي',
        ];
    }

    public static function normalize(string $value): string
    {
        $value = mb_strtolower(mb_trim($value));
        $value = strtr($value, self::replacements());
        $value = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}]/u', '', $value) ?? $value;
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return mb_trim($value);
    }

    /**
     * Narrow food vocabulary for experimental typed dish search, not a
     * general Arabizi decoder. Every Latin token must be understood; never
     * discard unknown qualifiers, translate merchant names, or map to IDs.
     *
     * @return list<string>|null
     */
    public static function transliteratedDishTerms(string $value): ?array
    {
        $words = preg_split('/\s+/u', self::normalize($value), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === [] || count($words) > 8) return null;
        $lexicon = [
            'shish'=>'شيش', 'sheesh'=>'شيش',
            'tawook'=>'طاووق', 'tawouk'=>'طاووق', 'tawuq'=>'طاووق', 'taouk'=>'طاووق',
            'kabab'=>'كباب', 'kebab'=>'كباب', 'kabob'=>'كباب',
            'halabi'=>'حلبي', 'halaby'=>'حلبي', '7alabi'=>'حلبي', '7alaby'=>'حلبي',
            'shawarma'=>'شاورما', 'shwarma'=>'شاورما', 'shawrma'=>'شاورما',
            'jaj'=>'دجاج', 'dajaj'=>'دجاج', 'djaj'=>'دجاج', 'djej'=>'دجاج',
            'falafel'=>'فلافل', 'falafil'=>'فلافل',
            'hummus'=>'حمص', 'hommus'=>'حمص', '7ummus'=>'حمص', '7omos'=>'حمص',
            'foul'=>'فول', 'ful'=>'فول',
            'mutabal'=>'متبل', 'moutabal'=>'متبل', 'moutabbal'=>'متبل', 'motabbal'=>'متبل', 'mutabbal'=>'متبل',
            'fatteh'=>'فته', 'fatte'=>'فته', 'fattee'=>'فته',
            'manakish'=>'مناقيش', 'manaqish'=>'مناقيش',
            'kunafa'=>'كنافه', 'knafeh'=>'كنافه', 'kunafeh'=>'كنافه',
        ];
        $translated = false;
        $terms = [];
        foreach ($words as $word) {
            if (isset($lexicon[$word])) {
                $translated = true;
                $terms[] = $lexicon[$word];
            } elseif (preg_match('/\A\p{Arabic}+\z/u', $word)) {
                $terms[] = self::dialectDishWord($word);
            } else {
                return null;
            }
        }
        return $translated ? array_values(array_unique($terms)) : null;
    }

    /** Conservative dish-name synonyms, without changing catalog text. */
    public static function dialectDishWord(string $word): string
    {
        return match ($word) {
            'جاج' => 'دجاج',
            'بتنجان' => 'باذنجان',
            'بطاطس' => 'بطاطا',
            'رز' => 'ارز',
            'بالسمنه', 'بسمنه' => 'بالسمن',
            'بالشعريه' => 'بالشعيريه',
            default => $word,
        };
    }

    /** Typed Arabic normalization only if a known whole dish word changes. */
    public static function dialectDishTerms(string $value): ?array
    {
        $words = preg_split('/\s+/u', self::normalize($value), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === [] || count($words) > 8) return null;
        $terms = [];
        foreach ($words as $word) {
            if (!preg_match('/\A\p{Arabic}+\z/u', $word)) return null;
            $terms[] = self::dialectDishWord($word);
        }
        return $terms !== $words ? array_values(array_unique($terms)) : null;
    }

    public static function likePattern(string $value, bool $prefix = false): string
    {
        $escaped = addcslashes(self::normalize($value), '%_\\');

        return ($prefix ? '' : '%').$escaped.'%';
    }

    /** SQL fragment is built ONLY for hard-coded, allowlisted columns. */
    public static function sql(string $column): string
    {
        if (! in_array($column, [
            'products.name',
            'restaurants.name',
            'products.description',
        ], true)) {
            throw new InvalidArgumentException('Unknown food-search SQL column.');
        }

        $expression = "LOWER(COALESCE({$column}, ''))";
        foreach (self::replacements() as $from => $to) {
            $expression = "REPLACE({$expression}, '{$from}', '{$to}')";
        }
        foreach (['ـ', 'َ', 'ً', 'ُ', 'ٌ', 'ِ', 'ٍ', 'ْ', 'ّ', 'ٰ'] as $mark) {
            $expression = "REPLACE({$expression}, '{$mark}', '')";
        }

        return $expression;
    }
}
