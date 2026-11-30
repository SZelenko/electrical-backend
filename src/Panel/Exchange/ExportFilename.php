<?php

declare(strict_types=1);

namespace App\Panel\Exchange;

use App\Http\AttachmentFilename;
use Symfony\Component\String\Slugger\SluggerInterface;

/**
 * The file names of a panel file export: the `Content-Disposition` of the single export
 * (`<panel name>.json`, RFC 6266, `filename*` UTF-8 with an ASCII fallback) and the entry names of the
 * bundle (panel-domain "Bundle entry names", cases in `shared/fixtures/panel-exchange/entry-names.json`).
 */
final readonly class ExportFilename
{
    private const int MAX_ENTRY_STEM_BYTES = 200;
    private const array RESERVED = ['CON', 'PRN', 'AUX', 'NUL', 'COM1', 'COM2', 'COM3', 'COM4', 'COM5', 'COM6', 'COM7', 'COM8', 'COM9', 'LPT1', 'LPT2', 'LPT3', 'LPT4', 'LPT5', 'LPT6', 'LPT7', 'LPT8', 'LPT9'];

    private AttachmentFilename $attachment;

    public function __construct(SluggerInterface $slugger)
    {
        $this->attachment = new AttachmentFilename($slugger);
    }

    public function disposition(string $panelName): string
    {
        return $this->attachment->disposition($panelName, '.json');
    }

    /**
     * The bundle entry name stem of a panel (without `.json`): control characters and `\ / : * ? " < > | %`
     * become `_` one for one, leading dots become `_` one for one, trailing dots and whitespace
     * (`\p{Z}` and `\s`) are stripped, the result is cut to 200 UTF-8 bytes on a code point boundary (and
     * stripped again), empty becomes `panel`, a Windows reserved base name (the part before the first dot) gets a `_` prefix.
     */
    public function entryStem(string $panelName): string
    {
        $stem = (string) preg_replace('/[\p{Cc}\\\\\/:*?"<>|%]/u', '_', $panelName);
        $stem = (string) preg_replace_callback('/^\.+/', static fn(array $m): string => str_repeat('_', \strlen($m[0])), $stem);
        $stem = self::stripTrailing($stem);
        $stem = self::stripTrailing(mb_strcut($stem, 0, self::MAX_ENTRY_STEM_BYTES, 'UTF-8'));
        if ('' === $stem) {
            return 'panel';
        }
        $base = explode('.', $stem, 2)[0];
        if (\in_array(strtoupper($base), self::RESERVED, true)) {
            return '_' . $stem;
        }

        return $stem;
    }

    /**
     * The unique entry file name (`<stem>.json`, ` (2)`, ` (3)`... before the extension) of a panel in one
     * bundle; names are compared after full Unicode lower-casing of the stem.
     *
     * @param array<string, true> $used lower-cased stems already taken, updated
     */
    public function uniqueEntryName(string $panelName, array &$used): string
    {
        $stem = $this->entryStem($panelName);
        for ($n = 1;; ++$n) {
            $candidate = 1 === $n ? $stem : $stem . ' (' . $n . ')';
            $key = mb_strtolower($candidate, 'UTF-8');
            if (!isset($used[$key])) {
                $used[$key] = true;

                return $candidate . '.json';
            }
        }
    }

    private static function stripTrailing(string $value): string
    {
        return (string) preg_replace('/[\p{Z}\s.]+$/u', '', $value);
    }
}
