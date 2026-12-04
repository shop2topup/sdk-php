<?php

declare(strict_types=1);

namespace Shop2Topup\Model;

use Shop2Topup\Internal\Json;
use Shop2Topup\Internal\Read;

/** One input the buyer must fill for a category (player id, zone, server...). Build your form from these. */
final class Field
{
    public const TYPE_TEXT = 'text';
    public const TYPE_NUMBER = 'number';
    public const TYPE_SINGLE_SELECT = 'single_select';
    public const TYPE_MULTI_SELECT = 'multi_select';

    /**
     * @param string               $name    the key to use in `fields` (orders->buy, players->check)
     * @param string               $type    text, number, single_select or multi_select
     * @param list<string>         $options allowed values for select types; empty otherwise
     * @param array<string, mixed> $raw
     */
    public function __construct(
        public readonly string $name,
        public readonly string $type,
        public readonly ?string $placeholder,
        public readonly array $options,
        public readonly array $raw
    ) {
    }

    /**
     * @internal
     * @param array<string, mixed> $raw
     */
    public static function fromApi(array $raw): self
    {
        return new self(
            Read::str($raw['field_name'] ?? null) ?? '',
            Read::str($raw['data_type'] ?? null) ?? self::TYPE_TEXT,
            Read::str($raw['placeholder'] ?? null),
            Read::strings($raw['select_options'] ?? null),
            Json::unmark($raw)
        );
    }
}
