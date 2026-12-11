<?php

declare(strict_types=1);

use Talyvane\Globalization\LocaleTag;

return [
    'canonicalizes language and region casing' => static function (): void {
        if (LocaleTag::canonicalize('en-ng') !== 'en-NG'
            || LocaleTag::canonicalize('fr-fr') !== 'fr-FR'
            || LocaleTag::canonicalize('fr') !== 'fr') {
            throw new RuntimeException('Language tags must be normalized to canonical BCP 47 casing.');
        }
    },
    'canonicalizes language script and region' => static function (): void {
        if (LocaleTag::canonicalize('zh-hans-cn') !== 'zh-Hans-CN'
            || LocaleTag::canonicalize('es-419') !== 'es-419') {
            throw new RuntimeException('Language-script-region tags must be canonicalized.');
        }
    },
    'rejects underscore locale identifiers and unsupported BCP 47 extensions' => static function (): void {
        foreach (['en_US', 'en-u-ca-gregory', 'x-private', 'en-999', 'zz', '', ' en-NG '] as $tag) {
            if (LocaleTag::canonicalize($tag) !== null) {
                throw new RuntimeException('Unsupported or malformed language tag was accepted: ' . $tag);
            }
        }
    },
    'rejects unsupported script and region subtags' => static function (): void {
        foreach (['en-Qaaa-US', 'en-QQ', 'xx-Latn-US'] as $tag) {
            if (LocaleTag::canonicalize($tag) !== null) {
                throw new RuntimeException('Unknown BCP 47 subtag was accepted: ' . $tag);
            }
        }
    },
];
