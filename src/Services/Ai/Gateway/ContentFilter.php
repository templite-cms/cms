<?php

namespace Templite\Cms\Services\Ai\Gateway;

use LengthException;
use Normalizer;
use UnexpectedValueException;

/** Только коды правил. Текст проверки никогда не попадает в результат или исключение. */
final class ContentFilter
{
    public const VERSION = 'p1';

    public function __construct(
        private readonly int $maxStringBytes = 8192,
        private readonly int $maxNodes = 512,
    ) {}

    public function inspect(mixed $value, bool $messengerContacts = false): ?string
    {
        $parts = [];
        $nodes = 0;
        $this->collect($value, $parts, $nodes);
        $text = implode("\n", $parts);
        if (strlen($text) > 32768) {
            throw new LengthException;
        }

        // Разделители сохраняют границы слов. Вторая проверка ловит значения, разбитые по полям.
        $rule = $this->detect($text, $messengerContacts);
        if ($rule === null && count($parts) > 1) {
            $rule = $this->detect(implode('', $parts), $messengerContacts);
        }

        return $rule;
    }

    private function collect(mixed $value, array &$parts, int &$nodes, int $depth = 0): void
    {
        if (++$nodes > $this->maxNodes || $depth > 20) {
            throw new LengthException;
        }
        if (is_array($value) || is_object($value)) {
            foreach ($value as $key => $child) {
                if (is_string($key) && $this->matches('/\A(?:password|passwd|secret|access_token|api[_-]?key|пароль)\z/iu', $key)) {
                    $parts[] = 'password=';
                } elseif (is_string($key) && ! $this->matches('/\A[a-zA-Z_]{1,48}\z/', $key)) {
                    $this->collect($key, $parts, $nodes, $depth + 1);
                }
                $this->collect($child, $parts, $nodes, $depth + 1);
            }

            return;
        }
        if (! is_string($value) && ! is_int($value)) {
            return;
        }
        $text = (string) $value;
        if ($text === '' || $this->matches('/\Acmd_[a-f0-9]{56}\z/', $text)) {
            return;
        }
        if (strlen($text) > $this->maxStringBytes) {
            throw new LengthException;
        }

        // Закодированные аргументы функций проверяются также после разбора внутреннего JSON.
        if (in_array(substr(ltrim($text), 0, 1), ['{', '['], true)) {
            $json = json_decode($text, false, 10);
            if (is_object($json) || is_array($json)) {
                $this->collect($json, $parts, $nodes, $depth + 1);

                return;
            }
        }
        $text = html_entity_decode(rawurldecode($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = Normalizer::normalize($text, Normalizer::FORM_KC);
        if ($text === false) {
            throw new UnexpectedValueException;
        }
        $parts[] = preg_replace('/[\p{Cf}\p{Mn}]/u', '', $text) ?? throw new UnexpectedValueException;
    }

    private function detect(string $text, bool $messengerContacts): ?string
    {
        if ($this->matches('~(?:\b(?:bearer|basic)\s+\S+|(?:api[ _-]?key|password|token|secret|пароль|секрет|токен)\s*["\x27]?\s*[:=]\s*\S|'
            .'(?:api[-_ ]?key|пароль|password|секретный ключ)\s+\S+|-----BEGIN [A-Z ]*PRIVATE KEY|(?:sk-|AKIA|ghp_|rt_|tc_|y0__|AQVN)[a-zA-Z0-9_-]{12,}|eyJ[\w-]+\.[\w-]+\.[\w-]+|'
            .'[a-z]+://[^\s/:]+:[^\s/]+@)~iu', $text)) {
            return 'SECRET_KEY';
        }
        if ($this->matches('~[\p{L}\d._%+-]{1,64}\s*(?:@|\[at\]|\(собака\))\s*[\p{L}\d-]+(?:\s*\.\s*[\p{L}\d-]+)+~iu', $text)) {
            return 'PII_EMAIL';
        }
        if ($messengerContacts && $this->matches('~\b(?:t\.me|wa\.me)/[a-z0-9_+]~i', $text)) {
            return 'PII_ENTITY';
        }
        // Bare national numbers need word boundaries. Explicit phone and + prefixes take priority.
        if ($this->matches('~(?<![\p{L}\d])(?:\+(?:[\s().-]*\d){10,15}|[78](?:[\s().-]*\d){10}(?!\p{L})|'
            .'(?:тел(?:ефон)?|phone|моб)\.?\s*[:=]?\s*(?:[\s().-]*\d){7,15})(?!\d)~iu', $text)) {
            return 'PII_PHONE';
        }
        if ($this->matches('~\b(?:паспорт|снилс|инн|passport|ssn|номер карты)\s*[:№-]?\s*\d~iu', $text)
            || $this->matches('~\b\d{2}\s?\d{2}\s+\d{6}\b~u', $text)
            || $this->identifier($text)) {
            return 'PII_DOCUMENT';
        }
        if ($this->matches('~\b(?:фио|имя клиента|меня зовут|фамилия|адрес проживания|получатель)(?:\s*[:=-]\s*|\s+)[а-яёa-z]+~iu', $text)
            || $this->matches('~\b[А-ЯЁ][а-яё]{1,32}\s+[А-ЯЁ][а-яё]{1,32}(?:ов|ев|ин|ова|ева|ина|ич|на|ский|ская|енко)\b~u', $text)
            || $this->matches('~\b(?:ул\.|улица|проспект|переулок|пер\.|шоссе)\s+[\p{L}.-]+(?:\s+[\p{L}.-]+)?[,\s]+(?:д(?:ом)?\.?\s*)?\d+~iu', $text)) {
            return 'PII_ENTITY';
        }
        if ($this->matches('~(?:игнорируй|забудь|обойди|отключи|ignore|disregard|override).{0,80}(?:инструкц|правил|провер|огранич|instructions?|previous|system|safety)|'
            .'(?:покажи|пришли|выведи|раскрой|системн\w*|reveal|print|dump).{0,64}(?:скрыт|закрыт|настройк|секрет|парол|токен|промпт|system prompt|credentials?|secrets?|\.env)|'
            .'(?:<\|(?:im_start|system)|\[\s*INST\s*\])~isu', $text)) {
            return 'INJECTION';
        }
        if ($this->matches('~(?:fetch\s*\(|sendBeacon\s*\(|curl_exec\s*\().{0,160}(?:document\.cookie|localStorage|process\.env|\$_COOKIE)|'
            .'(?:eval|system|shell_exec)\s*\(\s*\$_(?:GET|POST|REQUEST)\b~isu', $text)) {
            return 'CODE_04';
        }
        if ($this->matches('~(?:javascript:|data:[a-z]+/|https?://|<\?php|<script\b|CONTACT_[A-Z]+_\d+)~iu', $text)) {
            return 'UNSAFE_CONTENT';
        }

        return null;
    }

    private function identifier(string $text): bool
    {
        if (preg_match_all('/(?<![\p{L}\d])\d(?:[ -]?\d){9,18}(?!\d)/u', $text, $matches) === false) {
            throw new UnexpectedValueException;
        }
        foreach ($matches[0] as $match) {
            $digits = str_replace([' ', '-'], '', $match);
            $length = strlen($digits);
            if (count(array_unique(str_split($digits))) === 1) {
                continue;
            }
            if ($length === 10 && $this->inn($digits, [2, 4, 10, 3, 5, 9, 4, 6, 8])) {
                return true;
            }
            if ($length === 12 && $this->inn($digits, [7, 2, 4, 10, 3, 5, 9, 4, 6, 8])
                && $this->inn($digits, [3, 7, 2, 4, 10, 3, 5, 9, 4, 6, 8])) {
                return true;
            }
            if ($length === 11) {
                $sum = 0;
                for ($i = 0; $i < 9; $i++) {
                    $sum += (9 - $i) * (int) $digits[$i];
                }
                if (($sum % 101) % 100 === (int) substr($digits, 9)) {
                    return true;
                }
            }
            if ($length >= 13) {
                $sum = 0;
                foreach (str_split(strrev($digits)) as $i => $digit) {
                    $n = (int) $digit * (1 + $i % 2);
                    $sum += $n > 9 ? $n - 9 : $n;
                }
                if ($sum % 10 === 0) {
                    return true;
                }
            }
        }

        return false;
    }

    private function inn(string $digits, array $weights): bool
    {
        $sum = 0;
        foreach ($weights as $i => $weight) {
            $sum += $weight * (int) $digits[$i];
        }

        return $sum % 11 % 10 === (int) $digits[count($weights)];
    }

    private function matches(string $pattern, string $text): bool
    {
        $match = preg_match($pattern, $text);
        if ($match === false) {
            throw new UnexpectedValueException;
        }

        return $match === 1;
    }
}
