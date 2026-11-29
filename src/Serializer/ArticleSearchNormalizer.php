<?php
namespace App\Serializer;

use App\Entity\Cms\Article as ArticleEntity;
use App\Service\HtmlProcessorBase;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;


class ArticleSearchNormalizer implements NormalizerInterface
{
    public function __construct(
        #[Autowire(service: 'serializer.normalizer.object')]
        protected readonly NormalizerInterface $normalizer
    ) {}


    #[\Override]
    public function getSupportedTypes(?string $format): array
    {
        // false = not cacheable: supportsNormalization() depends on the context's groups, and the Serializer would
        // otherwise keep its first "yes" for every Article after it (NormalizerInterface::getSupportedTypes())
        return [ArticleEntity::class => false];
    }


    #[\Override]
    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        return $data instanceof ArticleEntity && in_array('searchable', $context['groups'] ?? [], true);
    }


    #[\Override]
    public function normalize(mixed $data, ?string $format = null, array $context = []): array
    {
        $normalizedData = $this->normalizer->normalize($data, $format, $context);

        $normalizedData["title"]    = static::normalizeForIndexing($normalizedData["title"]);
        $normalizedData["body"]     = static::normalizeForIndexing($normalizedData["body"]);

        return $normalizedData;
    }


    public static function normalizeForIndexing(?string $text) : string
    {
        if( empty($text) ) {
            return '';
        }

        $normalized = strip_tags($text);
        return HtmlProcessorBase::decode($normalized);
    }
}
