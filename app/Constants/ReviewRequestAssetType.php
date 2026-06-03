<?php

namespace App\Constants;

class ReviewRequestAssetType
{
    public const FRONT_DESK_SIGN = 'front_desk_sign';

    public const TABLE_TENT = 'table_tent';

    public const RECEIPT_INSERT = 'receipt_insert';

    public const EMAIL_SIGNATURE_BUTTON = 'email_signature_button';

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            self::FRONT_DESK_SIGN => __('Front Desk Sign'),
            self::TABLE_TENT => __('Table Tent'),
            self::RECEIPT_INSERT => __('Receipt Insert'),
            self::EMAIL_SIGNATURE_BUTTON => __('Email Signature Button'),
        ];
    }
}
