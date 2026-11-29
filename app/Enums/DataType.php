<?php

namespace App\Enums;

enum DataType: string
{
    case STRING = 'string';
    case TEXT = 'text';
    case INTEGER = 'integer';
    case DECIMAL = 'decimal';
    case BOOLEAN = 'boolean';
    case DATE = 'date';
    case DATETIME = 'datetime';

    /**
     * Short name for the UI.
     *
     * @return string
     */
    public function label(): string
    {
        return match ($this) {
            self::STRING => __('String'),
            self::TEXT => __('Text'),
            self::INTEGER => __('Integer'),
            self::DECIMAL => __('Decimal'),
            self::BOOLEAN => __('Boolean'),
            self::DATE => __('Date'),
            self::DATETIME => __('Date & time'),
        };
    }

    /**
     * What values the type holds, for the UI.
     *
     * @return string
     */
    public function description(): string
    {
        return match ($this) {
            self::STRING => __('Short text, up to 255 characters'),
            self::TEXT => __('Long text, can\'t be a unique key'),
            self::INTEGER => __('Whole numbers'),
            self::DECIMAL => __('Numbers with 2 decimal places'),
            self::BOOLEAN => __('Yes/no, true/false, 1/0'),
            self::DATE => __('Date without time'),
            self::DATETIME => __('Date with time'),
        };
    }
}
