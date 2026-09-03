<?php

namespace App\Services\Greplio;

enum GenericVisualMode: string
{
    case ObjectStillLife = 'OBJECT_STILL_LIFE';
    case MacroDetail = 'MACRO_DETAIL';
    case GenericEditorial = 'GENERIC_EDITORIAL';
    case Conceptual = 'CONCEPTUAL';
    case Abstract = 'ABSTRACT';

    /**
     * @return array<int, self>
     */
    public static function all(): array
    {
        return [
            self::ObjectStillLife,
            self::MacroDetail,
            self::GenericEditorial,
            self::Conceptual,
            self::Abstract,
        ];
    }

    public function label(): string
    {
        return match ($this) {
            self::ObjectStillLife => 'clean object still life',
            self::MacroDetail => 'macro detail of everyday texture or objects',
            self::GenericEditorial => 'generic editorial lifestyle photography',
            self::Conceptual => 'conceptual metaphor',
            self::Abstract => 'abstract visual composition',
        };
    }
}
