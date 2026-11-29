<?php

namespace App\Modules\MasterData\Services;

use App\Modules\Products\Services\ProductImportStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use ZipArchive;

class MasterDataEmbeddedImageExtractor
{
    /**
     * @return array<int, array{path: string, name: string}>
     */
    public function extract(string $workbookPath, string $resource): array
    {
        $zip = new ZipArchive;
        if ($zip->open($workbookPath) !== true) {
            throw new RuntimeException(__('master_data.invalid_workbook'));
        }
        $temporaryPaths = [];
        $maxImageBytes = min((int) config('product-import.image_bytes'), 2048 * 1024);
        try {
            $sheetRelationships = $this->xml($zip, 'xl/worksheets/_rels/sheet1.xml.rels', true);
            if ($sheetRelationships === null) {
                return [];
            }
            $drawingTargets = [];
            foreach ($sheetRelationships->getElementsByTagNameNS('*', 'Relationship') as $relationship) {
                if ($relationship->getAttribute('TargetMode') === 'External'
                    && ! $this->isSafeSupplierMailtoRelationship($zip, $relationship, $resource)) {
                    throw new RuntimeException(__('master_data.invalid_workbook'));
                }
                if (str_ends_with($relationship->getAttribute('Type'), '/drawing')) {
                    $drawingTargets[$relationship->getAttribute('Id')] = $this->resolveTarget(
                        'xl/worksheets',
                        $relationship->getAttribute('Target'),
                    );
                }
            }
            if ($drawingTargets === []) {
                return [];
            }
            if ($resource !== 'brands' || count($drawingTargets) !== 1) {
                throw new RuntimeException(__('master_data.invalid_workbook'));
            }
            $drawingPath = array_values($drawingTargets)[0];
            $drawingRelationshipsPath = dirname($drawingPath).'/_rels/'.basename($drawingPath).'.rels';
            $drawingRelationships = $this->xml($zip, $drawingRelationshipsPath);
            $mediaTargets = [];
            foreach ($drawingRelationships->getElementsByTagNameNS('*', 'Relationship') as $relationship) {
                if ($relationship->getAttribute('TargetMode') === 'External') {
                    throw new RuntimeException(__('master_data.invalid_workbook'));
                }
                $mediaTargets[$relationship->getAttribute('Id')] = $this->resolveTarget(
                    dirname($drawingPath),
                    $relationship->getAttribute('Target'),
                );
            }
            $drawing = $this->xml($zip, $drawingPath);
            $images = [];
            $totalBytes = 0;
            foreach (['oneCellAnchor', 'twoCellAnchor'] as $anchorType) {
                foreach ($drawing->getElementsByTagNameNS('*', $anchorType) as $anchor) {
                    $from = $anchor->getElementsByTagNameNS('*', 'from')->item(0);
                    $to = $anchor->getElementsByTagNameNS('*', 'to')->item(0);
                    if ($from === null || ($anchorType === 'twoCellAnchor' && $to === null)) {
                        throw new RuntimeException(__('master_data.ambiguous_image'));
                    }
                    $row = (int) $from->getElementsByTagNameNS('*', 'row')->item(0)?->textContent;
                    $column = (int) $from->getElementsByTagNameNS('*', 'col')->item(0)?->textContent;
                    if ($row < 1 || $column !== 1) {
                        throw new RuntimeException(__('master_data.ambiguous_image'));
                    }
                    if ($to !== null) {
                        $endRow = (int) $to->getElementsByTagNameNS('*', 'row')->item(0)?->textContent;
                        $endColumn = (int) $to->getElementsByTagNameNS('*', 'col')->item(0)?->textContent;
                        $endOffset = (int) $to->getElementsByTagNameNS('*', 'rowOff')->item(0)?->textContent;
                        if ($endRow < $row || $endRow > $row + 1 || ($endRow === $row + 1 && $endOffset !== 0) || $endColumn < $column) {
                            throw new RuntimeException(__('master_data.ambiguous_image'));
                        }
                    }
                    $embeddedId = $anchor->getElementsByTagNameNS('*', 'blip')->item(0)?->getAttributeNS(
                        'http://schemas.openxmlformats.org/officeDocument/2006/relationships',
                        'embed',
                    );
                    $mediaPath = $mediaTargets[$embeddedId] ?? null;
                    if (! is_string($mediaPath) || isset($images[$row + 1])) {
                        throw new RuntimeException(__('master_data.ambiguous_image'));
                    }
                    if (! preg_match('~\Axl/media/image[0-9]+\.(?:png|jpe?g|webp)\z~iD', $mediaPath)) {
                        throw new RuntimeException(__('master_data.invalid_image'));
                    }
                    $stream = $zip->getStream($mediaPath);
                    if ($stream === false) {
                        throw new RuntimeException(__('master_data.invalid_image'));
                    }
                    $path = tempnam(sys_get_temp_dir(), 'master-data-image-');
                    if ($path === false) {
                        fclose($stream);
                        throw new RuntimeException('Cannot allocate a temporary image file.');
                    }
                    $temporaryPaths[] = $path;
                    $output = fopen($path, 'wb');
                    if ($output === false) {
                        fclose($stream);
                        throw new RuntimeException('Cannot create a temporary image file.');
                    }
                    try {
                        $bytes = stream_copy_to_stream($stream, $output, $maxImageBytes + 1);
                    } finally {
                        fclose($stream);
                        fclose($output);
                    }
                    if ($bytes === false || $bytes < 1 || $bytes > $maxImageBytes) {
                        throw new RuntimeException(__('master_data.invalid_image'));
                    }
                    $totalBytes += $bytes;
                    if ($totalBytes > config('product-import.image_total_bytes')
                        || count($images) >= config('product-import.images')) {
                        throw new RuntimeException(__('master_data.image_limit'));
                    }
                    $name = basename($mediaPath);
                    $upload = new UploadedFile($path, $name, test: true);
                    try {
                        app(ProductImportStorage::class)->validateImage($upload);
                    } catch (ValidationException $exception) {
                        throw new RuntimeException(__('master_data.invalid_image'), previous: $exception);
                    }
                    $mime = $upload->getMimeType();
                    if ((str_ends_with(strtolower($name), '.png') && $mime !== 'image/png')
                        || (preg_match('/\.jpe?g$/iD', $name) === 1 && $mime !== 'image/jpeg')
                        || (str_ends_with(strtolower($name), '.webp') && $mime !== 'image/webp')) {
                        throw new RuntimeException(__('master_data.invalid_image'));
                    }
                    $images[$row + 1] = ['path' => $path, 'name' => $name];
                }
            }
            if (count($images) !== count($mediaTargets)) {
                throw new RuntimeException(__('master_data.invalid_image'));
            }

            return $images;
        } catch (\Throwable $exception) {
            $this->deleteTemporaryFiles($temporaryPaths);
            throw $exception;
        } finally {
            $zip->close();
        }
    }

    /**
     * @param  list<string>  $paths
     */
    public function deleteTemporaryFiles(array $paths): void
    {
        foreach ($paths as $path) {
            if (is_file($path) && ! unlink($path)) {
                throw new RuntimeException('Cannot remove a temporary embedded image.');
            }
        }
    }

    private function xml(ZipArchive $zip, string $path, bool $optional = false): ?\DOMDocument
    {
        $contents = $zip->getFromName($path);
        if ($contents === false && $optional) {
            return null;
        }
        if (! is_string($contents)) {
            throw new RuntimeException(__('master_data.invalid_workbook'));
        }
        $document = new \DOMDocument;
        if (! $document->loadXML($contents, LIBXML_NONET) || $document->doctype !== null) {
            throw new RuntimeException(__('master_data.invalid_workbook'));
        }

        return $document;
    }

    private function resolveTarget(string $base, string $target): string
    {
        if ($target === '' || str_contains($target, '\\') || str_contains($target, ':') || str_starts_with($target, '/')) {
            throw new RuntimeException(__('master_data.invalid_workbook'));
        }
        $parts = explode('/', $base.'/'.$target);
        $resolved = [];
        foreach ($parts as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if ($resolved === []) {
                    throw new RuntimeException(__('master_data.invalid_workbook'));
                }
                array_pop($resolved);

                continue;
            }
            $resolved[] = $part;
        }

        return implode('/', $resolved);
    }

    private function isSafeSupplierMailtoRelationship(
        ZipArchive $zip,
        \DOMElement $relationship,
        string $resource,
    ): bool {
        $target = $relationship->getAttribute('Target');
        if ($resource !== 'suppliers'
            || ! str_ends_with($relationship->getAttribute('Type'), '/hyperlink')
            || $relationship->getAttribute('Id') === ''
            || strlen($target) > 327
            || preg_match('/[\x00-\x20\x7F]/', $target) === 1
            || ! str_starts_with(strtolower($target), 'mailto:')) {
            return false;
        }
        $address = rawurldecode(substr($target, 7));
        if (str_contains($address, '?') || filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }

        $sheet = $this->xml($zip, 'xl/worksheets/sheet1.xml');
        foreach ($sheet->getElementsByTagNameNS('*', 'hyperlink') as $hyperlink) {
            if ($hyperlink->getAttributeNS(
                'http://schemas.openxmlformats.org/officeDocument/2006/relationships',
                'id',
            ) !== $relationship->getAttribute('Id')) {
                continue;
            }

            $reference = $hyperlink->getAttribute('ref');

            return preg_match('/\A[EF]([2-9]|[1-9][0-9]+)\z/D', $reference) === 1
                && (int) substr($reference, 1) <= config('master-data.max_rows') + 1;
        }

        return false;
    }
}
