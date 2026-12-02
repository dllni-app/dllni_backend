<?php

declare(strict_types=1);

namespace Modules\User\Services;

use App\Services\Search\MeilisearchCatalogGateway;
use App\Services\Search\OllamaRestaurantRanker;

/** Conservative language routing and independent menu-text evidence for descriptive search. */
final class RestaurantDescriptiveSearch
{
    /** Explicitly bound QA observer; never selected by an HTTP input. */
    public static function benchmarkObserver(): ?callable
    {
        $localHarness = (app()->runningInConsole() && app()->environment('local', 'testing'))
            || (PHP_SAPI === 'cli-server' && app()->environment('local'));
        if (!$localHarness || !app()->bound('qa.restaurant.descriptive_observer')) return null;
        $observer = app('qa.restaurant.descriptive_observer');
        return is_callable($observer) ? $observer : null;
    }

    /** Existing experiment flags or an explicitly bound local QA observer. */
    public static function enabled(): bool
    {
        return MeilisearchCatalogGateway::enabled() && (OllamaRestaurantRanker::enabled()
            || self::benchmarkObserver() !== null);
    }

    public static function requiresCompleteEvidence(string $text): bool
    {
        $text = self::stripRequestPrefix(RestaurantFoodSearchNormalizer::normalize($text));
        // Only generic composition introductions. A named dish after "شي من"
        // is still a named request, not a license to substitute other dishes.
        if (preg_match('/^شي(?:ء)?\s+(?:جوات[هو]|جواها|بداخله|بداخلها|معمول(?:ه)?\s+من)\s+\S/u', $text)) return true;
        return (bool) preg_match('/^شي(?:ء)?\s+من\s+(?:جاج|دجاج|لحم|لحمه)(?:\s+\S+)*?\s+(?:و\s*\S+|مع\s+\S+)/u', $text);
    }

    public static function stripRequestPrefix(string $text): string
    {
        // Only remove conversational introductions, never words within a dish name.
        // Preposition attached to an unambiguous food-family word after desire.
        $text = preg_replace('/^(ودي|ودنا)\s+ب(?=(?:شاورما|شاورمه|فلافل|حمص|فول|كباب|كنافه|مشاوي|متبل|شيش)(?:\s|$))/u', '$1 ', $text) ?? $text;
        $text = preg_replace('/^(?:(?:بديلي|بدي|بدنا|ودي|ودنا|اريدلي|اريد|نريد|ريدلي|ريد|عطيني|اعطيني|عطينا|اعطينا|هاتلي|هاتلنا|جيبلي|جيبلنا|حابب|حابه|ممكن|معلم|دخيلك|يعطيك العافيه|اذا بتريد|اذا بتريدي|اذا ممكن|لو سمحت|لو سمحتي|من فضلك|بليز)\s+)+/u', '', $text) ?? $text;
        return mb_trim(preg_replace('/\s+(?:من فضلك|لو سمحت|لو سمحتي|بليز)[.!؟?]*$/u', '', $text) ?? $text);
    }

    /** Replace only the generic composition introduction, not ingredient words. */
    public static function compositionEvidenceText(string $text): string
    {
        $text = self::stripRequestPrefix($text);
        return preg_replace('/^شي(?:ء)?\s+(?:جوات[هو]|جواها|بداخله|بداخلها|معمول(?:ه)?\s+من)\s+/u', 'شي فيه ', $text) ?? $text;
    }

    public static function matches(string $text): bool
    {
        $text = self::stripRequestPrefix($text);
        // Require an actual descriptive construction, not simply a dish
        // name followed by a cooking adjective (e.g. unavailable kibbeh).
        $prefix = '^';
        $modifier = '(?:بيتكون|يتكون|مكون|عباره عن|فيه|فيها|محش[وي]|مهروس|مطحون|محمص|مقلي|مشوي|عالفحم|عالسيخ|على الفحم|بارد|ساخن|مقرمش|كريمي|ناعم)';
        if (self::requiresCompleteEvidence($text)) return true;
        if (preg_match('/'.$prefix.'(?:شي(?:ء)?|اكله|حلا|مشروب)\s+'.$modifier.'/u', $text)) return true;
        if (preg_match('/'.$prefix.'(?:جاج|دجاج|لحم|لحمه)\s+/u',$text)
            && preg_match('/'.$modifier.'/u',$text)) return true;
        return (bool) preg_match('/'.$prefix.'(?:صحن|طبق|حبوب|قطع)\s+/u',$text)
            && (bool) preg_match('/(?:مهروس|مطحون|محمص|محش[وي]|مقلي)/u',$text)
            && (bool) preg_match('/(?:\sمع\s|\sعل[ىي] شكل\s|\sمن\s)/u',$text);
    }

    /** @return list<string> */
    public static function terms(string $text): array
    {
        $text=RestaurantFoodSearchNormalizer::normalize($text);
        $tokens=preg_split('/[^\p{L}]+/u',$text,-1,PREG_SPLIT_NO_EMPTY)?:[];
        $out=[];
        $stop=['بدي','بدنا','اريد','عطيني','اعطيني','حابب','حابه','ممكن','معلم','شي','شيء','اكله','حلا','مشروب','صحن','طبق','حبوب','قطع','نوع','شكل','بيتكون','يتكون','مكون','عباره','عن','فيه','فيها','من','مع','علي','على','في','عندكن','عندكم','شو','اللي','و','او','هذا','هاد','لشخصين','شخصين','للعيله','تحت','حدود','الف'];
        $aliases=['جاج'=>'دجاج','بتنجان'=>'باذنجان','نعنع'=>'نعناع','سمنه'=>'سمن','بسمنه'=>'سمن','بالسمن'=>'سمن','عالفحم'=>'فحم','عالسيخ'=>'سيخ','اسياخ'=>'سيخ','عليالفحم'=>'فحم','رز'=>'ارز','بندوره'=>'طماطم','خضره'=>'خضار','محشي'=>'محشو','محشيه'=>'محشو','محشوه'=>'محشو',
            // Only known culinary prepositional forms; never strip every ب,
            // since that would corrupt words like بصل and برتقال.
            'بصوص'=>'صوص','بصلصه'=>'صلصه','بجبنه'=>'جبنه','بثوم'=>'ثوم','بثوميه'=>'ثوميه',
            'بزيت'=>'زيت','بلبن'=>'لبن','بطحينه'=>'طحينه','بليمون'=>'ليمون','بحليب'=>'حليب',
            'بسكر'=>'سكر','بعسل'=>'عسل'];
        foreach($tokens as $word){
            if(in_array($word,$stop,true))continue;
            if(mb_strlen($word)>3&&str_starts_with($word,'و'))$word=mb_substr($word,1);
            if(preg_match('/^(?:بال|وال|لل)(.+)$/u',$word,$m)&&mb_strlen($m[1])>=3)$word=$m[1];
            elseif(str_starts_with($word,'ال')&&mb_strlen($word)>4)$word=mb_substr($word,2);
            $word=$aliases[$word]??$word;
            // Normalize feminine adjective/noun ending without broad fuzzy stemming.
            if(mb_strlen($word)>=5&&str_ends_with($word,'ه'))$word=mb_substr($word,0,-1);
            if(mb_strlen($word)<3||in_array($word,$stop,true))continue;
            $out[$word]=true;
        }
        return array_keys($out);
    }

    /** Evidence is relevance support, never recipe/absence or allergen verification. */
    public static function evidence(array $terms,string $name,string $description): int
    {
        $matched=array_values(array_intersect($terms,self::terms($name.' '.$description)));
        $descriptors=['بارد','ساخن','مشوي','مشويه','مقلي','مقل','محمص','مهروس','مطحون','مقرمش','ناعم','كريمي','طازج','فحم','سيخ'];
        // A broad cooking-method request needs all its explicit descriptors
        // documented; a single shared adjective never establishes relevance.
        if(array_diff($matched,$descriptors)===[] && count($matched)!==count($terms))return 0;
        $minimum=max(2,(int)ceil(count($terms)/2));
        return count($matched)>=$minimum?count($matched):0;
    }
}
