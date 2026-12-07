<?php declare(strict_types=1);

namespace EasyAdmin\Stdlib;

use DOMDocument;
use DOMXPath;
use Omeka\Api\Representation\AbstractResourceEntityRepresentation;
use Omeka\Api\Representation\MediaRepresentation;
use Omeka\Api\Representation\ValueRepresentation;

/**
 * Write the public values of selected properties into the iptc and xmp metadata
 * of the jpeg thumbnails of a media.
 *
 * The existing metadata are kept: iptc datasets are merged and the xmp packet
 * is updated. Each property is written in xmp with its own namespace, and the
 * main dublin core terms are mapped to the standard iptc and xmp fields.
 */
class ThumbnailMetadata
{
    /**
     * Iptc dataset and max length of the main dublin core terms.
     */
    const IPTC = [
        'dcterms:title' => ['2#005', 64],
        'dcterms:subject' => ['2#025', 64],
        'dcterms:creator' => ['2#080', 32],
        'dcterms:identifier' => ['2#103', 32],
        'dcterms:rights' => ['2#116', 128],
        'dcterms:description' => ['2#120', 2000],
    ];

    /**
     * Xmp dublin core element and container of the main dublin core terms.
     */
    const XMP_DC = [
        'dcterms:title' => ['title', 'Alt'],
        'dcterms:subject' => ['subject', 'Bag'],
        'dcterms:creator' => ['creator', 'Seq'],
        'dcterms:identifier' => ['identifier', null],
        'dcterms:rights' => ['rights', 'Alt'],
        'dcterms:description' => ['description', 'Alt'],
    ];

    const NS_X = 'adobe:ns:meta/';
    const NS_RDF = 'http://www.w3.org/1999/02/22-rdf-syntax-ns#';
    const NS_DC = 'http://purl.org/dc/elements/1.1/';
    const NS_XMP_RIGHTS = 'http://ns.adobe.com/xap/1.0/rights/';
    const XMP_HEADER = "http://ns.adobe.com/xap/1.0/\x00";

    /**
     * @var string[]
     */
    protected array $terms;

    /**
     * @var string[] Terms excluded when all properties are written.
     */
    protected array $excludedTerms;

    protected string $basePath;

    /**
     * @var string[]
     */
    protected array $types;

    public function __construct(array $terms, array $excludedTerms, string $basePath, array $types)
    {
        $this->terms = array_values(array_filter($terms));
        $this->excludedTerms = array_values(array_filter($excludedTerms));
        $this->basePath = rtrim($basePath, '/');
        $this->types = $types;
    }

    public function hasTerms(): bool
    {
        return $this->terms && $this->types;
    }

    /**
     * Write the metadata in all the thumbnails of a media.
     *
     * @return int The number of updated files.
     */
    public function write(MediaRepresentation $media): int
    {
        if (!$this->terms || !$media->hasThumbnails()) {
            return 0;
        }
        $values = $this->values($media);
        if (!$values) {
            return 0;
        }
        $count = 0;
        foreach ($this->types as $type) {
            $path = $this->basePath . '/' . $type . '/' . $media->storageId() . '.jpg';
            if (is_file($path) && is_writable($path) && $this->writeFile($path, $values)) {
                ++$count;
            }
        }
        return $count;
    }

    /**
     * Values of the selected properties of the media, else of its item.
     *
     * @return array Terms as keys, with namespace, prefix, local name and the
     * list of strings.
     */
    protected function values(MediaRepresentation $media): array
    {
        $result = [];
        $terms = $this->terms;
        if (in_array('all', $terms, true)) {
            $terms = array_diff(array_merge(
                array_keys($media->values()),
                array_keys($media->item()->values())
            ), $this->excludedTerms);
        }
        foreach (array_unique($terms) as $term) {
            $values = $this->publicValues($media, $term) ?: $this->publicValues($media->item(), $term);
            $strings = [];
            $vocabulary = null;
            /** @var ValueRepresentation $value */
            foreach ($values as $value) {
                $vocabulary ??= $value->property()->vocabulary();
                $resource = $value->valueResource();
                $string = $resource ? $resource->displayTitle() : ($value->value() ?? $value->uri() ?? '');
                $string = trim(strip_tags((string) $string));
                if ($string !== '') {
                    $strings[] = $string;
                }
            }
            if ($strings && $vocabulary) {
                [, $local] = explode(':', $term, 2);
                $result[$term] = [
                    'namespace' => $vocabulary->namespaceUri(),
                    'prefix' => $vocabulary->prefix(),
                    'local' => $local,
                    'values' => array_values(array_unique($strings)),
                ];
            }
        }
        return $result;
    }

    /**
     * Public values of a property, without the private linked resources.
     *
     * The job runs with the rights of its owner, so the private values are
     * available.
     *
     * @return ValueRepresentation[]
     */
    protected function publicValues(AbstractResourceEntityRepresentation $resource, string $term): array
    {
        return array_values(array_filter(
            $resource->value($term, ['all' => true]),
            fn (ValueRepresentation $value) => $value->isPublic()
                && (!$value->valueResource() || $value->valueResource()->isPublic())
        ));
    }

    protected function writeFile(string $path, array $values): bool
    {
        $content = @file_get_contents($path);
        if (!$content || substr($content, 0, 2) !== "\xFF\xD8") {
            return false;
        }

        $content = $this->embedIptc($path, $content, $values);
        if ($content === null) {
            return false;
        }
        $content = $this->embedXmp($content, $values);

        $temp = $path . '.tmp';
        if (file_put_contents($temp, $content) === false) {
            return false;
        }
        return rename($temp, $path);
    }

    /**
     * Merge the iptc datasets of the dublin core terms with the existing ones.
     */
    protected function embedIptc(string $path, string $content, array $values): ?string
    {
        $info = [];
        @getimagesizefromstring($content, $info);
        $datasets = isset($info['APP13']) ? (iptcparse($info['APP13']) ?: []) : [];

        $hasChange = false;
        foreach (self::IPTC as $term => [$dataset, $maxLength]) {
            if (isset($values[$term])) {
                $list = $values[$term]['values'];
                // Only the keywords are repeatable.
                $list = $dataset === '2#025' ? $list : [implode(' ; ', $list)];
                $datasets[$dataset] = array_map(fn ($v) => mb_strcut($v, 0, $maxLength, 'UTF-8'), $list);
                $hasChange = true;
            }
        }
        if (!$hasChange) {
            return $content;
        }

        // Utf-8 coded character set.
        $datasets['1#090'] = ["\x1B%G"];
        ksort($datasets);

        $binary = '';
        foreach ($datasets as $key => $list) {
            [$record, $number] = array_map('intval', explode('#', $key));
            foreach ((array) $list as $value) {
                $value = (string) $value;
                if (strlen($value) > 32767) {
                    continue;
                }
                $binary .= chr(0x1C) . chr($record) . chr($number) . pack('n', strlen($value)) . $value;
            }
        }

        $result = @iptcembed($binary, $path);
        return is_string($result) ? $result : null;
    }

    /**
     * Update the xmp packet of the jpeg, or create it.
     */
    protected function embedXmp(string $content, array $values): string
    {
        [$segment, $packet] = $this->findXmp($content);

        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->preserveWhiteSpace = false;
        $doc->formatOutput = true;
        if ($packet === null || !@$doc->loadXML($packet)) {
            $doc->loadXML('<?xpacket begin="' . "\xEF\xBB\xBF" . '" id="W5M0MpCehiHzreSzNTczkc9d"?>'
                . '<x:xmpmeta xmlns:x="' . self::NS_X . '"><rdf:RDF xmlns:rdf="' . self::NS_RDF . '"/></x:xmpmeta>'
                . '<?xpacket end="w"?>');
        }

        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('rdf', self::NS_RDF);
        $rdf = $xpath->query('//rdf:RDF')->item(0);
        if (!$rdf) {
            return $content;
        }

        $namespaces = ['rdf' => self::NS_RDF];
        $properties = '';
        foreach ($values as $term => $data) {
            $prefix = $this->prefix($namespaces, $data['prefix'], $data['namespace']);
            $properties .= $this->xmpProperty($xpath, $prefix, $data['namespace'], $data['local'], $data['values'], count($data['values']) > 1 ? 'Bag' : null);
            if (isset(self::XMP_DC[$term])) {
                [$local, $container] = self::XMP_DC[$term];
                $list = $container === null || $container === 'Alt' ? [implode(' ; ', $data['values'])] : $data['values'];
                $prefix = $this->prefix($namespaces, 'dc', self::NS_DC);
                $properties .= $this->xmpProperty($xpath, $prefix, self::NS_DC, $local, $list, $container);
            }
        }
        if (isset($values['dcterms:rights'])) {
            $prefix = $this->prefix($namespaces, 'xmpRights', self::NS_XMP_RIGHTS);
            $properties .= $this->xmpProperty($xpath, $prefix, self::NS_XMP_RIGHTS, 'Marked', ['True'], null);
        }

        // Remove the descriptions emptied by the replacements.
        foreach (iterator_to_array($xpath->query('//rdf:Description[not(*)]')) as $node) {
            if ($node->attributes->length <= 1) {
                $node->parentNode->removeChild($node);
            }
        }

        // A fragment declares the namespaces once, on the description.
        $declarations = '';
        foreach ($namespaces as $prefix => $namespace) {
            $declarations .= sprintf(' xmlns:%s="%s"', $prefix, htmlspecialchars($namespace, ENT_XML1 | ENT_QUOTES));
        }
        $fragment = $doc->createDocumentFragment();
        if (!$fragment->appendXML('<rdf:Description rdf:about=""' . $declarations . '>' . $properties . '</rdf:Description>')) {
            return $content;
        }
        $rdf->appendChild($fragment);

        $xml = $doc->saveXML();
        $xml = preg_replace('~^<\?xml[^>]*\?>\s*~', '', $xml);
        $data = self::XMP_HEADER . $xml;
        // The size of a jpeg segment is limited.
        if (strlen($data) + 2 > 0xFFFF) {
            return $content;
        }
        $newSegment = "\xFF\xE1" . pack('n', strlen($data) + 2) . $data;

        if ($segment) {
            return substr_replace($content, $newSegment, $segment[0], $segment[1]);
        }
        return substr_replace($content, $newSegment, $this->insertPosition($content), 0);
    }

    /**
     * Prefix of a namespace, renamed when it is already used by another one.
     */
    protected function prefix(array &$namespaces, string $prefix, string $namespace): string
    {
        $base = $prefix;
        $i = 0;
        while (isset($namespaces[$prefix]) && $namespaces[$prefix] !== $namespace) {
            $prefix = $base . ++$i;
        }
        $namespaces[$prefix] = $namespace;
        return $prefix;
    }

    /**
     * Remove the existing property from all descriptions and return the new one
     * as xml.
     */
    protected function xmpProperty(DOMXPath $xpath, string $prefix, string $namespace, string $local, array $list, ?string $container): string
    {
        $xpath->registerNamespace('ns', $namespace);
        foreach (iterator_to_array($xpath->query('//rdf:Description/ns:' . $local)) as $node) {
            $node->parentNode->removeChild($node);
        }

        $escape = fn ($v) => htmlspecialchars((string) $v, ENT_XML1 | ENT_QUOTES);
        $name = $prefix . ':' . $local;
        if ($container === null) {
            return '<' . $name . '>' . $escape(reset($list)) . '</' . $name . '>';
        }
        $lang = $container === 'Alt' ? ' xml:lang="x-default"' : '';
        $items = '';
        foreach ($list as $value) {
            $items .= '<rdf:li' . $lang . '>' . $escape($value) . '</rdf:li>';
        }
        return '<' . $name . '><rdf:' . $container . '>' . $items . '</rdf:' . $container . '></' . $name . '>';
    }

    /**
     * Find the xmp segment of a jpeg.
     *
     * @return array The offset and length of the segment, and the packet.
     */
    protected function findXmp(string $content): array
    {
        $offset = 2;
        $length = strlen($content);
        while ($offset + 4 <= $length && $content[$offset] === "\xFF") {
            $marker = ord($content[$offset + 1]);
            // Start of scan: no more metadata.
            if ($marker === 0xDA) {
                break;
            }
            $size = unpack('n', substr($content, $offset + 2, 2))[1];
            if ($marker === 0xE1 && substr($content, $offset + 4, strlen(self::XMP_HEADER)) === self::XMP_HEADER) {
                $packet = substr($content, $offset + 4 + strlen(self::XMP_HEADER), $size - 2 - strlen(self::XMP_HEADER));
                return [[$offset, $size + 2], $packet];
            }
            $offset += $size + 2;
        }
        return [null, null];
    }

    /**
     * Position after the app0 (jfif) and app1 (exif) segments.
     */
    protected function insertPosition(string $content): int
    {
        $offset = 2;
        $length = strlen($content);
        while ($offset + 4 <= $length && $content[$offset] === "\xFF") {
            $marker = ord($content[$offset + 1]);
            if ($marker !== 0xE0 && $marker !== 0xE1) {
                break;
            }
            $offset += unpack('n', substr($content, $offset + 2, 2))[1] + 2;
        }
        return $offset;
    }
}
