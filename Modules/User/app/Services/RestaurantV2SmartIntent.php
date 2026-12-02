<?php

declare(strict_types=1);

namespace Modules\User\Services;

use Modules\Resturants\Models\FoodDiscoveryCategory;
use Illuminate\Support\Facades\Log;
use App\Services\Search\MeilisearchCatalogGateway;
use App\Services\Search\OllamaRestaurantRanker;
use Throwable;

/** Translate natural language into the existing catalog's validated search constraints. */
final class RestaurantV2SmartIntent
{
    private const SERVING_COUNT_PATTERN = '/(?<![\p{L}\p{N}])(?:(?:يكفي|تكفي)\s+)?ل?([0-9]+|واحد|اثنين|اتنين|تنين|ثلاثه?|تلاته?|اربع(?:ه)?|خمسه?|سته?|سبعه?|ثمانيه?|تمانيه?|ثمان|تمان|تسعه?|عشره?)\s*(?:اشخاص|شخص|افراد|انفار|نفرات|نفر)(?![\p{L}\p{N}])/u';
    private const TWO_SERVINGS_PATTERN = '/(?<![\p{L}\p{N}])ل?(?:شخصين|شخصان|نفرين)(?![\p{L}\p{N}])/u';
    private const DIALECT_BUDGET_PATTERN = '/(?<![\p{L}\p{N}])(?:سعر(?:ها|ه)?\s+)?(?:تحت|اقل من|بحدود|حدود|ما يزيد عن|ما يتجاوز|ما يطلع عن|لحد|حد اقصي|حتى)\s*([0-9]{1,3}(?:,[0-9]{3})+|[0-9]+(?:[.,][0-9]+)?|عشره|عشر|عشرين|ثلاثين|تلاتين|اربعين|خمسين|ستين|سبعين|ثمانين|تمانين|تسعين|ميه|مايه|مائه)(?![\p{L}\p{N}])(?:\s*(الف)(?![\p{L}\p{N}]))?(?:\s*(?:ليره|ليرات|ل\.س|syp)(?![\p{L}\p{N}]))?/u';

    public function __construct(private SmartSearchIntentService $intent, private RestaurantSmartSearchService $semantic) {}

    public function resolve(string $query, array $filters, bool $coordinates): array
    {
        $normalized = RestaurantFoodSearchNormalizer::normalize(strtr($query, ['٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9']));
        $strict = MeilisearchCatalogGateway::enabled() || OllamaRestaurantRanker::enabled();
        if ($strict) {
            $normalized = strtr($normalized, ['۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٫'=>'.','٬'=>',']);
            // Preserve explicit exclusions by translating equivalent markers,
            // not by treating them as positive dish words.
            $normalized = preg_replace('/(?<![\p{L}\p{N}])(?:من غير|ما يكون فيها|ما يكون فيه|مافيها|مافيه)(?=\s|$)/u', 'بدون', $normalized) ?? $normalized;
        }
        $negations = $this->explicitNegations($normalized);
        $positiveText = $negations['positiveText'];
        $aliases = [
            'shawarma'=>['شاورما','شاورمه','shawarma'],
            'burger'=>['برغر','برجر','بركر','burger'],
            'pizza'=>['بيتزا','pizza'],
            'grill'=>['مشاوي','كباب','شيش طاووق','grill'],
            'fried-chicken'=>['بروستد','بروست','دجاج مقرمش','fried chicken'],
            'falafel'=>['فلافل','falafel'],
            'potato'=>['بطاطا','بطاطس','fries'],
            'salads'=>['سلطه','سلطات','salad'],
            'pastries'=>['معجنات','فطائر','pastries'],
            'breakfast'=>['فطور','فول','breakfast'],
            'pasta'=>['باستا','معكرونه','مكرونه','pasta'],
            'asian'=>['سوشي','اسيوي','sushi'],
            'desserts'=>['حلويات','كنافه','dessert'],
            'drinks'=>['مشروبات','عصير','drink'],
            'sides'=>['مقبلات','sides'],
        ];
        $families = FoodDiscoveryCategory::query()->where('is_active', true)->orderBy('sort_order')->get();
        foreach ($families as $family) {
            $aliases[$family->slug] = array_unique([...($aliases[$family->slug] ?? []), ...($family->aliases ?? []), $family->name_ar, $family->name_en ?? '', $family->slug]);
        }
        $slug = null;
        foreach ($aliases as $key => $words) {
            foreach ($words as $word) {
                $word = RestaurantFoodSearchNormalizer::normalize($word);
                if ($word !== '' && str_contains($positiveText, $word)) {
                    $slug = $key;
                    break 2;
                }
            }
        }
        // Existing intent provider supports Gemini and a local fallback. Local
        // extraction protects explicit category and budget constraints regardless of model output.
        $parsed = $this->intent->interpret('restaurant', $query, 'ar', allowLocalRestaurant: true);
        $notes = [];
        $budget = $strict ? $this->dialectBudget($normalized) : $this->budget($normalized);
        $parsedBudget = is_numeric($parsed['maxPrice'] ?? null) ? (float) $parsed['maxPrice'] : null;
        $budget ??= $parsedBudget;
        if ($budget !== null && $budget >= 0) {
            $filters['maxPrice'] = min($filters['maxPrice'] ?? $budget, $budget);
        }
        $category = $slug === null ? null : $families->firstWhere('slug', $slug);
        if ($category !== null) {
            if (isset($filters['foodCategoryId']) && (int) $filters['foodCategoryId'] !== (int) $category->id) {
                $filters['candidateIds'] = [];
                $notes[] = 'التصنيف المطلوب يتعارض مع التصنيف المحدد.';
            } else {
                $filters['foodCategoryId'] = $category->id;
            }
        }
        // Negations are not positive preferences. Presentation exclusions
        // use the existing typed catalog; ingredient claims require reviewed data.
        $requestedTypes = match (true) {
            (bool) preg_match($strict ? '/عايلي|للعيله|لعيله|family meal/u' : '/عايلي|للعيله|family meal/u', $positiveText) => ['family_meal'],
            (bool) preg_match('/وجبه|وجبات|كومبو|\bcombo\b|\bmeal\b/u', $positiveText) => ['meal', 'combo', 'dish'],
            (bool) preg_match('/سندويش|ساندويش|سندويتش|sandwich/u', $positiveText) => ['sandwich', 'burger'],
            default => [],
        };

        $excludedTypes = $negations['types'];
        foreach ($parsed['excludedItemTypes'] ?? [] as $type) {
            $excludedTypes = [...$excludedTypes, ...$this->presentationTypes((string) $type)];
        }
        $excludedTypes = array_values(array_unique($excludedTypes));
        if ($excludedTypes !== []) {
            $filters['excludedItemTypes'] = $excludedTypes;
        }
        $explicit = $filters['itemTypes'] ?? [];
        $allowed = $requestedTypes === [] ? $explicit : ($explicit === [] ? $requestedTypes : array_values(array_intersect($explicit, $requestedTypes)));
        if ($allowed !== [] || $explicit !== [] || $requestedTypes !== []) {
            $filters['itemTypes'] = array_values(array_diff($allowed, $excludedTypes));
            if ($filters['itemTypes'] === []) $filters['candidateIds'] = [];
        }

        $excludedProteins = array_values(array_unique([...$negations['proteins'], ...($parsed['excludedProteins'] ?? [])]));
        if ($excludedProteins !== []) {
            $filters['excludedTerms'] = $excludedProteins;
            $notes[] = 'استبعاد حسب اسم الطبق ووصفه، وليس ضماناً للمكونات.';
        }
        $protein = null;
        if (preg_match('/دجاج|جاج|chicken/u', $positiveText)) {
            $protein = 'دجاج';
        } elseif (preg_match('/لحم|لحمه|beef/u', $positiveText)) {
            $protein = 'لحم';

        }
        if ($protein !== null) {
            if (in_array($protein, $excludedProteins, true)) {
                // A provider's inferred protein may not override explicit negation.
                if (!in_array($protein, $negations['proteins'], true) || preg_match($protein === 'دجاج' ? '/دجاج|جاج|chicken/u' : '/لحم|لحمه|beef/u', $positiveText)) {
                    $filters['candidateIds'] = [];
                }
                $protein = null;
            } else {
                $filters['requiredTerm'] = $protein;
            }
        }

        $excluded = array_values(array_unique(array_filter(array_map(
            fn ($term) => RestaurantFoodSearchNormalizer::normalize((string) $term),
            [...$negations['ingredients'], ...($parsed['excludedAttributes'] ?? [])],
        ))));
        if ($negations['unresolved']) {
            $filters['candidateIds'] = [];
            $notes[] = 'لا توجد بيانات موثقة للتحقق من جميع الاستبعادات المطلوبة.';
        }
        if ($excluded !== []) {
            $filters['ingredientExclusions'] = $excluded;
            $notes[] = 'الاستبعاد حسب مكونات الوصفة التي أكدها المطعم؛ لا يضمن عدم التلوث المتبادل.';
        }
        if ($strict) {
            $servings = $this->servingCount($positiveText);
        } else {
            // Preserve the flag-off provider contract until the local experiment is accepted.
            $servings = null;
            if (preg_match('/شخصين|شخصان|لشخصين/u', $normalized)) {
                $servings = 2;
            } elseif (preg_match('/(?:ل)?([0-9]+)\s*اشخاص/u', $normalized, $match)) {
                $servings = (int) $match[1];
            } elseif (preg_match('/للعيله|عائليه/u', $normalized)) {
                $servings = 3;
            }
        }

        if ($servings !== null) {
            $filters['servings'] = max(1, $servings);
            $notes[] = 'تم البحث في عدد الحصص الموثق للوجبة.';
        }
        if (($parsed['nearby'] ?? false) && $coordinates && ($filters['sort'] ?? 'relevance') === 'relevance') {
            $filters['sort'] = 'nearest';
        } elseif (($parsed['lowPrice'] ?? false) && ($filters['sort'] ?? 'relevance') === 'relevance') {
            $filters['sort'] = 'price_asc';
        } elseif (($parsed['highRating'] ?? false) && ($filters['sort'] ?? 'relevance') === 'relevance') {
            $filters['sort'] = 'rating';
        } elseif (($parsed['fastPreparation'] ?? false) && ($filters['sort'] ?? 'relevance') === 'relevance') {
            $filters['sort'] = 'fastest';
        }
        if (is_numeric($parsed['maxPreparationMinutes'] ?? null)) {
            $filters['maxPreparationMinutes'] = (int) $parsed['maxPreparationMinutes'];
        }
        $text = mb_substr((string) ($parsed['searchText'] ?? $query), 0, 100);
        if ($strict && (($parsed['goal'] ?? '') !== 'find_restaurant' || $category !== null)) {
            // For the local experiment, do not let broad category membership or
            // unconstrained semantic candidates replace an explicitly named dish.
            $raw = $this->dishText($positiveText);
            // Detection aliases can identify a specific dish (e.g. tawook);
            // only canonical category names and reviewed family aliases can
            // deliberately turn a text search into category-only browsing.
            $familyAliases = $category === null ? [] : [
                $category->name_ar, $category->name_en ?? '', $category->slug, ...($category->aliases ?? []),
            ];
            $text = $this->specificDishText($raw, $familyAliases);
            // Named dishes and explicit exclusions keep their strict path.
            // This is an internal route marker, not user-controlled input.
            if (RestaurantDescriptiveSearch::enabled() && !$negations['unresolved']
                && !array_key_exists('candidateIds', $filters)
                && empty($negations['ingredients']) && empty($negations['proteins']) && empty($negations['types'])
                && RestaurantDescriptiveSearch::matches($positiveText)) {
                $filters['descriptiveQuery'] = $query;
                $filters['descriptiveEvidence'] = $this->dishText(RestaurantDescriptiveSearch::compositionEvidenceText($positiveText), preserveProtein: true);
            }
            if ($text !== '') {
                $filters['requiredDishTerms'] = array_values(array_unique(preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: []));
            } elseif ($category === null && !array_key_exists('candidateIds', $filters)) {
                $filters['candidateIds'] = [];
            }
        } elseif ($category !== null) {
            // Existing production behavior remains until the local experiment is accepted.
            $text = '';
        } elseif (!array_key_exists('candidateIds', $filters) && ($parsed['goal'] ?? '') !== 'find_restaurant') {
            try {
                $matches = $this->semantic->search($parsed, 50);
                $ids = collect($matches['bestMatches'] ?? [])->pluck('id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
                if ($ids !== []) {
                    $filters['candidateIds'] = $ids;
                    $text = '';
                }
            } catch (Throwable $e) {
                Log::warning('Restaurant V2 semantic search unavailable', ['type' => $e::class]);
            }
        }
        return ['text' => $text, 'filters' => $filters, 'interpretation' => [
            'searchText' => $text,
            'foodCategoryId' => $category?->id,
            'foodCategoryName' => $category?->name_ar,
            'requiredAttribute' => $protein,
            'servings' => $servings,
            'ingredientExclusions' => $filters['ingredientExclusions'] ?? [],
            'maxPrice' => $filters['maxPrice'] ?? null,
            'sort' => $filters['sort'] ?? 'relevance',
            'notes' => $notes,
            'source' => $parsed['source'] ?? 'fallback',
        ]];
    }

    /** @return list<string> */
    private function presentationTypes(string $type): array
    {
        return match ($type) {
            'sandwich' => ['sandwich', 'burger'],
            'meal' => ['meal', 'combo', 'dish'],
            'burger', 'pizza', 'drink', 'dessert', 'salad', 'dish', 'combo', 'family_meal', 'breakfast' => [$type],
            default => [],
        };
    }

    /** Extract explicit negation before positive category/protein/type inference. */
    private function explicitNegations(string $text): array
    {
        $types = [];
        $proteins = [];
        $ingredients = [];
        $unresolved = false;
        $text = preg_replace_callback(
            '/(?:مو فيها|مش فيها|ما في|من دون|بدون|بلا|without)\s+(.+?)(?=\s+(?:و?(?:بدون|بلا|من دون)|تحت|اقل من|بحدود|حدود|لشخصين|للعيله|مو|مش|ما بدي)\b|[؛.!?]|$)/u',
            function (array $match) use (&$ingredients, &$unresolved): string {
                $parts = preg_split('/\s*[,،]\s*|\s+و\s*/u', mb_trim($match[1]), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                foreach ($parts as $part) {
                    $part = mb_trim($part);
                    if ($part === '' || mb_strlen($part) > 50) {
                        $unresolved = true;
                    } else {
                        $ingredients[] = $part;
                    }
                }
                if ($parts === []) $unresolved = true;
                return ' ';
            },
            $text,
        ) ?? $text;
        $text = preg_replace_callback(
            '/(?:مو|مش|ما بدي)\s+(?:ال)?(سندويشه?|ساندويش(?:ه)?|سندويتش(?:ه)?|وجبه|وجبات|كومبو|برغر|برجر|لحمه?|دجاج|جاج|sandwich|meal|beef|chicken)(?=\s|[،,.؛!?]|$)/u',
            function (array $match) use (&$types, &$proteins): string {
                $term = $match[1];
                if (preg_match('/لحم|beef/u', $term)) $proteins[] = 'لحم';
                elseif (preg_match('/جاج|chicken/u', $term)) $proteins[] = 'دجاج';
                elseif (preg_match('/سندويش|ساندويش|سندويتش|sandwich/u', $term)) $types = [...$types, ...$this->presentationTypes('sandwich')];
                elseif (preg_match('/وجبه|وجبات|كومبو|meal/u', $term)) $types = [...$types, ...$this->presentationTypes('meal')];
                else $types[] = 'burger';
                return ' ';
            },
            $text,
        ) ?? $text;
        // This common price idiom is a preference, not a forbidden ingredient.
        $text = preg_replace('/(?:مو|مش)\s+غالي(?=\s|[،,.؛!?]|$)/u', ' ', $text) ?? $text;
        // Unrecognized negative clauses must not be silently discarded.
        $unresolved = $unresolved || (bool) preg_match('/(?:مو|مش|ما بدي|بدون|بلا|من دون|without)\s+\S+/u', $text);
        return ['positiveText'=>mb_trim(preg_replace('/\s+/u', ' ', $text) ?? $text), 'types'=>$types, 'proteins'=>$proteins, 'ingredients'=>$ingredients, 'unresolved'=>$unresolved];
    }

    /** Remove explicit filter/filler words, retaining names and distinguishing terms. */
    private function dishText(string $text, bool $preserveProtein = false): string
    {
        $text = RestaurantDescriptiveSearch::stripRequestPrefix($text);
        $text = preg_replace(self::DIALECT_BUDGET_PATTERN, ' ', $text) ?? $text;
        $text = preg_replace(self::SERVING_COUNT_PATTERN, ' ', $text) ?? $text;
        $text = preg_replace(self::TWO_SERVINGS_PATTERN, ' ', $text) ?? $text;
        $text = preg_replace('/(?<!\p{L})(?:للعيله|لعيله|عايليه|عايلي|عائليه|family meal)(?!\p{L})/u', ' ', $text) ?? $text;
        $filler = 'بدي|اريد|عطيني|دورلي|شو|عندكن|عندكم|في|من|وجبه|وجبات|سندويشه|سندويش|ساندويش|ساندويشه|سندويتش|كومبو|meal|sandwich';
        if (!$preserveProtein) $filler .= '|دجاج|جاج|لحمه|لحم|chicken|beef';
        $text = preg_replace('/(?<![\p{L}\p{N}])(?:'.$filler.')(?![\p{L}\p{N}])/u', ' ', $text) ?? $text;
        // A few ordinary Syrian-to-standard lexical variants; no dish-ID mapping.
        $text = preg_replace('/(?<!\p{L})بتنجان(?!\p{L})/u', 'باذنجان', $text) ?? $text;
        $text = preg_replace('/(?<!\p{L})(?:بسمنه|بالسمنه)(?!\p{L})/u', 'بالسمن', $text) ?? $text;
        $text = preg_replace('/(?<!\p{L})رز(?!\p{L})/u', 'ارز', $text) ?? $text;
        // Common spoken spelling for vermicelli, retaining attached articles.
        $text = preg_replace('/(?<!\p{L})(ب?ال)?شعريه(?!\p{L})/u', '$1شعيريه', $text) ?? $text;
        $text = preg_replace('/[،,.؛!?]+/u', ' ', $text) ?? $text;
        return mb_substr(mb_trim(preg_replace('/\s+/u', ' ', $text) ?? $text), 0, 100);
    }

    private function specificDishText(string $text, array $categoryAliases): string
    {
        foreach ($categoryAliases as $alias) {
            if ($text === RestaurantFoodSearchNormalizer::normalize((string) $alias)) return '';
        }
        return $text;
    }

    /** Interpret person counts only; pieces, prices and preparation times are not servings. */
    private function servingCount(string $text): ?int
    {
        $counts = [];
        if (preg_match(self::TWO_SERVINGS_PATTERN, $text)) $counts[] = 2;
        if (preg_match_all(self::SERVING_COUNT_PATTERN, $text, $matches)) {
            foreach ($matches[1] as $word) {
                $counts[] = ctype_digit($word) ? (int) $word : match ($word) {
                    'واحد' => 1, 'اثنين', 'اتنين', 'تنين' => 2,
                    'ثلاث', 'ثلاثه', 'تلات', 'تلاته' => 3,
                    'اربع', 'اربعه' => 4, 'خمس', 'خمسه' => 5,
                    'ست', 'سته' => 6, 'سبع', 'سبعه' => 7,
                    'ثمان', 'ثماني', 'ثمانيه', 'تمان', 'تماني', 'تمانيه' => 8,
                    'تسع', 'تسعه' => 9, 'عشر', 'عشره' => 10,
                };
            }
        }
        // Do not silently choose the lower count when multiple explicit counts exist.
        if ($counts !== []) return max($counts);
        return preg_match('/للعيله|لعيله|عايليه|عايلي|عائليه/u', $text) ? 3 : null;
    }

    private function dialectBudget(string $text): ?float
    {
        if (!preg_match_all(self::DIALECT_BUDGET_PATTERN, $text, $matches, PREG_SET_ORDER)) return $this->budget($text);
        $values = [];
        foreach ($matches as $match) {
            $word = $match[1];
            $number = is_numeric(str_replace(',', '.', $word)) || preg_match('/^[0-9]/', $word)
                ? (float) (preg_match('/^[0-9]{1,3}(?:,[0-9]{3})+$/', $word) ? str_replace(',', '', $word) : str_replace(',', '.', $word))
                : match ($word) {
                    'عشره','عشر'=>10, 'عشرين'=>20, 'ثلاثين','تلاتين'=>30, 'اربعين'=>40,
                    'خمسين'=>50, 'ستين'=>60, 'سبعين'=>70, 'ثمانين','تمانين'=>80, 'تسعين'=>90,
                    'ميه','مايه','مائه'=>100,
                };
            $values[] = $number * (!empty($match[2]) ? 1000 : 1);
        }
        return min($values);
    }

    public function budget(string $text): ?float
    {
        if (preg_match('/(?:تحت|اقل من|حدود|بحدود|ما يزيد عن|حتى)\s*([0-9]{1,3}(?:,[0-9]{3})+|[0-9]+(?:[.,][0-9]+)?)\s*(الف)?/u', $text, $m)) {
            $number = preg_match('/^[0-9]{1,3}(?:,[0-9]{3})+$/', $m[1]) ? str_replace(',', '', $m[1]) : str_replace(',', '.', $m[1]);
            return (float) $number * (!empty($m[2]) ? 1000 : 1);
        }
        if (preg_match('/(?:تحت|اقل من|حدود|بحدود|حتى)\s*(عشره|عشر|عشرين|ثلاثين|اربعين|خمسين|ستين|سبعين|ثمانين|تسعين|ميه|مايه|مئه|مية|مائة)\s*الف/u', $text, $m)) {
            return 1000.0 * match ($m[1]) {
                'عشره','عشر'=>10,'عشرين'=>20,'ثلاثين'=>30,'اربعين'=>40,'خمسين'=>50,'ستين'=>60,'سبعين'=>70,'ثمانين'=>80,'تسعين'=>90,default=>100,
            };
        }
        return null;
    }
}
