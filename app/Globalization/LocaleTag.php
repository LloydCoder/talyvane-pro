<?php

declare(strict_types=1);

namespace Talyvane\Globalization;

use Symfony\Component\Intl\Countries;
use Symfony\Component\Intl\Languages;
use Symfony\Component\Intl\Scripts;

final class LocaleTag
{
    /**
     * Supports the application locale profile: language[-Script][-REGION].
     * BCP 47 extensions, private-use subtags and numeric M.49 regions are
     * intentionally rejected until the full IANA registry importer is enabled.
     */
    public static function canonicalize(string $tag): ?string
    {
        if ($tag === '' || $tag !== trim($tag) || strlen($tag) > 24
            || !preg_match('/^[A-Za-z]{2,3}(?:-[A-Za-z]{4})?(?:-(?:[A-Za-z]{2}|[0-9]{3}))?$/D', $tag)) {
            return null;
        }

        $parts = explode('-', $tag);
        $language = strtolower($parts[0]);
        if (!Languages::exists($language)) {
            return null;
        }

        $canonical = [$language];
        $index = 1;
        if (isset($parts[$index]) && preg_match('/^[A-Za-z]{4}$/D', $parts[$index])) {
            $script = strtoupper($parts[$index][0]) . strtolower(substr($parts[$index], 1));
            if (!Scripts::exists($script)) {
                return null;
            }
            $canonical[] = $script;
            $index++;
        }

        if (isset($parts[$index])) {
            $region = strtoupper($parts[$index]);
            if (preg_match('/^[A-Z]{2}$/D', $region)) {
                if (!Countries::exists($region)) {
                    return null;
                }
            } elseif (preg_match('/^[0-9]{3}$/D', $region)) {
                if (!Locales::exists(implode('_', [...$canonical, $region]))) {
                    return null;
                }
            } else {
                return null;
            }
            $canonical[] = $region;
            $index++;
        }

        if ($index !== count($parts)) {
            return null;
        }

        return implode('-', $canonical);
    }
}
