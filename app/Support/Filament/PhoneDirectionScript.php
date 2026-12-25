<?php

declare(strict_types=1);

namespace App\Support\Filament;

use Illuminate\Support\HtmlString;

final class PhoneDirectionScript
{
    public static function render(): HtmlString
    {
        return new HtmlString(<<<'HTML'
        <script>
            (() => {
                // Do not observe the entire document: Filament/Livewire mutates large
                // tables frequently, and a full-tree rescan can block touch scrolling.
                const selector = 'input[type="tel"], input[name*="phone" i], input[id*="phone" i], a[href^="tel:"], .fi-phone-ltr';
                const markLtr = (element) => {
                    if (element.getAttribute('dir') === 'ltr') return;
                    element.setAttribute('dir', 'ltr');
                    element.style.unicodeBidi = 'isolate';
                    element.style.textAlign = 'left';
                };
                const normalizeFields = () => {
                    document.querySelectorAll(selector).forEach(markLtr);
                };
                if (document.readyState === 'loading') {
                    document.addEventListener('DOMContentLoaded', normalizeFields, { once: true });
                } else {
                    normalizeFields();
                }
                document.addEventListener('livewire:navigated', normalizeFields);
                // Dynamically inserted form controls are normalized only when used.
                document.addEventListener('focusin', (event) => {
                    if (event.target instanceof Element && event.target.matches(selector)) {
                        markLtr(event.target);
                    }
                });
            })();
        </script>
        HTML);
    }
}
