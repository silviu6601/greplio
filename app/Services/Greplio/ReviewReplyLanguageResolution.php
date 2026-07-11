<?php

namespace App\Services\Greplio;

readonly class ReviewReplyLanguageResolution
{
    public function __construct(
        public string $textUsedForReply,
        public string $replyLanguage,
        public string $replyLanguageSource,
        public bool $languageMetadataConflict,
        public bool $isRatingOnly,
        public bool $providerOriginalLanguageWithoutOriginalText = false,
    ) {}
}
