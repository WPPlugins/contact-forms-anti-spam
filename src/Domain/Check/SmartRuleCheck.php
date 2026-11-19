<?php

declare(strict_types=1);

namespace Maspik\Domain\Check;

use Maspik\Domain\Check\Support\SmartRules;
use Maspik\Domain\Model\Field;
use Maspik\Domain\Model\FieldType;
use Maspik\Domain\Model\Violation;

if (! defined('ABSPATH')) {
    exit;
}


/**
 * One opt-in "Smart rule" (see SmartRules). Each rule is its own check with
 * its own id, so the log, the stats and the per-rule visitor message all name
 * the exact rule that blocked a submission.
 *
 * Field coverage:
 *  - gibberish: text, message and email fields (email: dotted Gmail only)
 *  - only links: message fields (a name field holding a link is a different
 *    signal, left to the URL and text rules)
 *  - hacking attempts: text and message fields
 */
final class SmartRuleCheck implements FieldCheck
{
    /** @var string */
    private $rule;

    public function __construct(string $rule)
    {
        if (! in_array($rule, SmartRules::all(), true)) {
            throw new \InvalidArgumentException("Unknown smart rule '$rule'");
        }
        $this->rule = $rule;
    }

    public function id(): string
    {
        return $this->rule;
    }

    public function supports(string $type): bool
    {
        switch ($this->rule) {
            case SmartRules::GIBBERISH:
                return in_array($type, [FieldType::TEXT, FieldType::TEXTAREA, FieldType::EMAIL], true);
            case SmartRules::MOSTLY_LINKS:
                return $type === FieldType::TEXTAREA;
            default:
                return $type === FieldType::TEXT || $type === FieldType::TEXTAREA;
        }
    }

    public function check(Field $field): ?Violation
    {
        $found = self::detect($this->rule, $field->value, $field->type);
        if ($found === null) {
            return null;
        }

        return new Violation(
            $this->id(),
            sprintf('%s: *!%s!*', $found[0], $found[1]),
            $this->rule,
            $field->value,
            $field->name
        );
    }

    /**
     * What $rule found in $value for a field of $type, or null.
     *
     * @return array{0: string, 1: string}|null [label, matched text]
     */
    public static function detect(string $rule, string $value, string $type): ?array
    {
        if ($value === '') {
            return null;
        }

        switch ($rule) {
            case SmartRules::GIBBERISH:
                return SmartRules::gibberish(
                    $value,
                    $type === FieldType::EMAIL,
                    $type === FieldType::TEXTAREA && mb_strlen($value, 'UTF-8') > SmartRules::CASE_MAX_MESSAGE
                );
            case SmartRules::MOSTLY_LINKS:
                $hit = SmartRules::mostlyLinks($value);

                return $hit !== null ? ['Message is mostly links', $hit] : null;
            case SmartRules::INJECTION:
                $hit = SmartRules::injection($value);

                return $hit !== null ? ['Looks like a hacking attempt', $hit] : null;
        }

        return null;
    }
}
