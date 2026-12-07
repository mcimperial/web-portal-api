<?php

namespace Tests\Unit;

use Modules\ClientMasterlist\App\Support\Exports\CsvAttachmentMerger;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

class CsvAttachmentMergerTest extends TestCase
{
    public function test_additional_skip_columns_align_all_rows_with_the_header(): void
    {
        $current = "\xEF\xBB\xBF\"Account Code\",\"First Name\",\"Plan Type\"\r\n"
            . "\"account\",\"Principal\",\"Principal\"\r\n";
        $additional = "\xEF\xBB\xBF\"Attachment\",\"Reason\",\"Remarks\",\"Account Code\",\"First Name\",\"Plan Type\"\r\n"
            . "\"url\",\"overage\",\"do not enroll, skipped hierarchy\",\"account\",\"Dependent\",\"Dependent\"\r\n";

        $result = CsvAttachmentMerger::merge($current, $additional);

        $this->assertSame(
            "\xEF\xBB\xBF\"Attachment\",\"Reason\",\"Remarks\",\"Account Code\",\"First Name\",\"Plan Type\"\r\n"
            . "\"\",\"\",\"\",\"account\",\"Principal\",\"Principal\"\r\n"
            . "\"url\",\"overage\",\"do not enroll, skipped hierarchy\",\"account\",\"Dependent\",\"Dependent\"\r\n",
            $result['csv']
        );
        $this->assertSame(1, $result['current_rows']);
        $this->assertSame(1, $result['additional_rows']);
    }

    public function test_both_exports_keep_their_dynamic_columns_and_quoted_values(): void
    {
        $current = "\"Remarks\",\"Name\",\"Required Document\"\r\n"
            . "\"skip\",\"First, \\\"\"Quoted\\\"\"\",\"document\"\r\n";
        $additional = "\"Name\",\"Extra\"\r\n\"Second\nLine\",\"value\"\r\n";

        $result = CsvAttachmentMerger::merge($current, $additional);

        $this->assertSame(
            "\xEF\xBB\xBF\"Remarks\",\"Name\",\"Required Document\",\"Extra\"\r\n"
            . "\"skip\",\"First, \\\"\"Quoted\\\"\"\",\"document\",\"\"\r\n"
            . "\"\",\"Second\nLine\",\"\",\"value\"\r\n",
            $result['csv']
        );
    }

    public function test_empty_additional_export_keeps_original_attachment(): void
    {
        $current = "\xEF\xBB\xBF\"Name\"\r\n\"Principal\"\r\n";
        $result = CsvAttachmentMerger::merge($current, "\"Name\",\"Remarks\"\r\n");

        $this->assertSame($current, $result['csv']);
        $this->assertSame(0, $result['additional_rows']);
    }

    public function test_duplicate_header_labels_are_kept_separate(): void
    {
        $result = CsvAttachmentMerger::merge(
            "\"Name\",\"Name\"\r\n\"first\",\"second\"\r\n",
            "\"Remarks\",\"Name\",\"Name\"\r\n\"skip\",\"third\",\"fourth\"\r\n"
        );

        $this->assertSame(
            "\xEF\xBB\xBF\"Remarks\",\"Name\",\"Name\"\r\n"
            . "\"\",\"first\",\"second\"\r\n\"skip\",\"third\",\"fourth\"\r\n",
            $result['csv']
        );
    }

    public function test_rejects_rows_that_do_not_match_their_header(): void
    {
        $this->expectException(UnexpectedValueException::class);

        CsvAttachmentMerger::merge("\"Name\"\r\n\"Principal\"\r\n", "\"Name\"\r\n\"extra\",\"Dependent\"\r\n");
    }
}
