<?php

namespace App\Translation;

use App\Entity\Citizen;
use App\Entity\User;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\DisallowedRawHtml\DisallowedRawHtmlExtension;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\Extension\TaskList\TaskListExtension;
use League\CommonMark\MarkdownConverter;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Translation\MessageCatalogueInterface;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\Translation\LocaleAwareInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use function Sentry\captureException;

class ICUTranslator implements TranslatorInterface, TranslatorBagInterface, LocaleAwareInterface
{
    private TranslatorInterface $_decorated;
    private Security $_security;
    private ?MarkdownConverter $_converter = null;

    public function __construct(TranslatorInterface $translator, Security $security) {
        $this->_decorated = $translator;
        $this->_security = $security;
    }

    /**
     * Creating the converter is expensive, so it is only done once and then used for all translations
     */
    private function getConverter(): MarkdownConverter {
        if ($this->_converter) return $this->_converter;

        $environment = new Environment([
            'html_input' => "allow"
        ]);
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new DisallowedRawHtmlExtension());
        $environment->addExtension(new StrikethroughExtension());
        $environment->addExtension(new TableExtension());
        $environment->addExtension(new TaskListExtension());

        return $this->_converter = new MarkdownConverter($environment);
    }

    static array $gender_map = [ 0 => 'none', 1 => 'male', 2 => 'female' ];

    public function trans(?string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
    {
        /** @var User $u */
        $u = $this->_security->getUser();
        $pass_trough = [
            'ref__icu' => $u !== null ? ($u->getUseICU() ? 'on' : 'off') : 'off',
            'ref__gender' => null
        ];

        $no_md = false;

        foreach ($parameters as $key => $value) {

            if ($value === null) continue;

            if ($key === '__no_md') {
                $no_md = $value;
                continue;
            }

            $key = str_replace(['{','}'],'', $key);
            $raw = false;
            if (str_ends_with($key, '__raw')) {
                $key = substr($key, 0, -5);
                $raw = true;
            }
            if (is_a( $value, User::class )) {
                /** @var User $value */
                $pass_trough["{$key}__gender"] ??= static::$gender_map[(int)$value->getPreferredPronoun()];
                $pass_trough["ref__gender"] ??= $pass_trough["{$key}__gender"];
                if (!$raw) $pass_trough[$key] = $value->getName();
            } elseif (is_a( $value, Citizen::class )) {
                /** @var Citizen $value */
                $pass_trough["{$key}__gender"] ??= static::$gender_map[(int)$value->getUser()->getPreferredPronoun()];
                $pass_trough["ref__gender"] ??= $pass_trough["{$key}__gender"];

                if (!$raw) $pass_trough[$key] = $value->getName();
            } elseif (!is_array( $value ) && !$raw) {
                $pass_trough[$key] = $value;
                $pass_trough["{$key}__copy"] = $value;
            }

            if (!$raw && isset($parameters["{$key}__tag"])) {
                $attr = '';
                if (isset($parameters["{$key}__attr"]))
                    $attr = is_array( $parameters["{$key}__attr"] )
                        ? implode(' ', array_map( fn(string $key, mixed $value) => "$key=\"$value\"", array_keys( $parameters["{$key}__attr"] ), array_values( $parameters["{$key}__attr"] ) ))
                        : $parameters["{$key}__attr"];
                $pass_trough[$key] = "<{$parameters["{$key}__tag"]} $attr class=\"" . ($parameters["{$key}__class"] ?? '') . "\">{$pass_trough[$key]}</{$parameters["{$key}__tag"]}>";
            }
        }

        // Plural rules only work with plain numbers. If a translation applies them to a number that has been wrapped in HTML,
        // use the matching raw_* parameter instead.
        foreach ($pass_trough as $key => $value) {
            if (!str_starts_with($key, 'raw_') || !is_numeric($value)) continue;

            $name = substr($key, 4);
            if (!isset($pass_trough[$name]) || is_numeric($pass_trough[$name])) continue;

            $message = $this->getCatalogue($locale)->get((string)$id, $domain ?? 'messages');
            if (preg_match('/\{\s*' . preg_quote($name, '/') . '\s*,\s*(plural|selectordinal)\s*,/', $message))
                $pass_trough[$name] = $value;
        }

        $pass_trough['ref__gender'] ??= static::$gender_map[(int)$u?->getPreferredPronoun() ?? 0];
        $pass_trough['user__gender'] ??= static::$gender_map[(int)$u?->getPreferredPronoun() ?? 0];

        try {
            $string = $this->_decorated->trans($id,$pass_trough,$domain,$locale);
        } catch (\Throwable $e) {
            captureException($e);
            $string = $id;
        }


        if (!$no_md) {
            # We put the string in 1 line and replace multiple spaces with only one
            $string = preg_replace("#\n#mi", "", $string);
            $string = preg_replace("# {2,}#mi", " ", $string);

            $string = $this->getConverter()->convert($string);
            $string = preg_replace('#<p>(.*)</p>#i', '$1', $string);
            $string = html_entity_decode($string);
        }

        return trim($string);
    }

    public function getCatalogue(?string $locale = null): MessageCatalogueInterface
    {
        return $this->_decorated->getCatalogue($locale);
    }

    public function setLocale(string $locale): void
    {
        $this->_decorated->setLocale($locale);
    }

    public function getLocale(): string {
        return $this->_decorated->getLocale();
    }

    public function getCatalogues(): array
    {
        return $this->_decorated->getCatalogues();
    }
}
