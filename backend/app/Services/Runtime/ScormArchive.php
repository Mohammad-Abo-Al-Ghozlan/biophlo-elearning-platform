<?php

namespace App\Services\Runtime;

use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Validation\ValidationException;
use ZipArchive;

final class ScormArchive
{
    public const MAX_BYTES = 104857600;

    public function standard(string $path): string
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            $this->reject();
        }
        try {
            if ($zip->numFiles < 2 || $zip->numFiles > 6000) {
                $this->reject();
            }
            $entries = [];
            $total = 0;
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $stat = $zip->statIndex($index);
                if ($stat === false || ! $this->safePath($stat['name']) || $stat['encryption_method'] !== ZipArchive::EM_NONE) {
                    $this->reject();
                }
                $name = strtolower(rtrim($stat['name'], '/'));
                $total += $stat['size'];
                if (isset($entries[$name]) || $stat['size'] > self::MAX_BYTES || $total > 5 * self::MAX_BYTES
                    || $stat['size'] > max(4096, 200 * $stat['comp_size'])) {
                    $this->reject();
                }
                if ($zip->getExternalAttributesIndex($index, $os, $attr) && $os === ZipArchive::OPSYS_UNIX
                    && ! in_array(($attr >> 16) & 0170000, [0, 0040000, 0100000], true)) {
                    $this->reject();
                }
                $entries[$name] = $stat['name'];
            }
            $stat = $zip->statName('imsmanifest.xml');
            if ($stat === false || $stat['size'] > 1048576) {
                $this->reject();
            }
            $xml = $zip->getFromName('imsmanifest.xml', 1048577);
            $document = new DOMDocument;
            if (! is_string($xml) || stripos($xml, '<!DOCTYPE') !== false || preg_match('/\x00/', $xml) !== 0
                || ! @$document->loadXML($xml, LIBXML_NONET) || $document->doctype !== null || $document->documentElement?->localName !== 'manifest') {
                $this->reject();
            }
            $xpath = new DOMXPath($document);
            $schema = trim((string) $xpath->evaluate('string(/*/*[local-name()="metadata"]/*[local-name()="schema"])'));
            $version = trim((string) $xpath->evaluate('string(/*/*[local-name()="metadata"]/*[local-name()="schemaversion"])'));
            $standard = match (true) {
                $schema === 'ADL SCORM' && $version === '1.2' => 'scorm_1_2',
                $schema === 'ADL SCORM' && preg_match('/^(?:2004\s*)?(?:4th\s*Edition|1\.3)$/i', $version) === 1 => 'scorm_2004',
                default => $this->reject(),
            };
            $resources = $xpath->query('/*/*[local-name()="resources"]/*[local-name()="resource"]');
            $items = $xpath->query('/*/*[local-name()="organizations"]//*[local-name()="item"]/@identifierref');
            $references = [];
            foreach ($items ?: [] as $item) {
                $references[$item->nodeValue] = true;
            }
            $found = false;
            foreach ($resources ?: [] as $resource) {
                if (! $resource instanceof DOMElement || ! isset($references[$resource->getAttribute('identifier')])) {
                    continue;
                }
                $type = '';
                foreach ($resource->attributes as $attribute) {
                    if (strtolower($attribute->localName) === 'scormtype') {
                        $type = strtolower($attribute->value);
                    }
                }
                if ($type !== 'sco') {
                    continue;
                }
                $href = rawurldecode(explode('?', $resource->getAttribute('href'), 2)[0]);
                if (! $this->safePath($href) || ! preg_match('/\.x?html?\z/i', $href) || ($entries[strtolower($href)] ?? null) !== $href) {
                    $this->reject();
                }
                $found = true;
            }
            if (! $found) {
                $this->reject();
            }

            return $standard;
        } finally {
            $zip->close();
        }
    }

    private function safePath(string $path): bool
    {
        return $path !== '' && strlen($path) <= 512 && ! str_starts_with($path, '/')
            && strpbrk($path, '\\:%?#') === false && preg_match('/[\x00-\x1f\x7f]/', $path) === 0
            && array_intersect(explode('/', rtrim($path, '/')), ['', '.', '..']) === [];
    }

    private function reject(): never
    {
        throw ValidationException::withMessages(['file' => 'Provide an intact, supported SCORM ZIP with a local manifest and launch file.']);
    }
}
