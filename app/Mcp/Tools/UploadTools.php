<?php

namespace App\Mcp\Tools;

use App\Mcp\Call;
use App\Mcp\Result;
use App\Mcp\S;
use App\Mcp\Tool;
use App\Mcp\ToolError;
use App\Mcp\Uploads;
use App\Models\McpUpload;
use App\Services\Uploads\DocumentExtractor;

/** Section 3 of spec 02: getting files in, checking for duplicates, reading them, attaching them. */
final class UploadTools
{
    /** @return list<Tool> */
    public static function tools(): array
    {
        $purpose = S::enum(McpUpload::PURPOSES, 'What the file is');

        return [
            Tool::make('get_upload_url', 'Start an upload: returns an upload_id and a signed URL (15 minutes). PUT the raw file bytes to the URL. Up to 20 MB; PDF, JPG/PNG/HEIC, XLSX/CSV, EML, MT940, CAMT.053 XML.')
                ->scope('write:documents')
                ->args(['filename!' => S::string('', 255), 'mime' => S::string('', 120), 'size!' => S::int('Bytes'), 'purpose!' => $purpose])
                ->handle(function (array $a, Call $call) {
                    $start = app(Uploads::class)->start($call->token, $a['filename'], $a['mime'] ?? null, (int) $a['size'], $a['purpose']);

                    return Result::ok(['upload_id' => $start['upload']->uuid, 'upload_url' => $start['url'], 'method' => 'PUT', 'expires_at' => $start['expires_at']],
                        'PUT the file to upload_url within 15 minutes.');
                }),

            Tool::make('upload_file_base64', 'Upload a file of up to 15 MB in one call, as base64. If the same file was uploaded before, the earlier upload is returned instead.')
                ->scope('write:documents')
                ->args(['filename!' => S::string('', 255), 'mime' => S::string('', 120), 'content_base64!' => S::string('The file, base64-encoded'), 'purpose!' => $purpose])
                ->handle(function (array $a, Call $call) {
                    $upload = app(Uploads::class)->fromBase64($call->token, $a['filename'], $a['mime'] ?? null, $a['content_base64'], $a['purpose']);

                    return Result::ok(self::describe($upload), $upload->getAttribute('duplicate_notice') ?? "Received {$upload->original_name} as {$upload->uuid}.");
                }),

            Tool::make('get_upload', 'An upload\'s status, size, SHA-256, where an identical file is already stored, and any extraction so far.')
                ->args(['upload_id!' => S::string()])
                ->handle(function (array $a) {
                    $upload = McpUpload::where('uuid', $a['upload_id'])->first() ?? throw new ToolError("No upload {$a['upload_id']}.");

                    return Result::ok(self::describe($upload), "{$upload->original_name}: {$upload->status}.");
                }),

            Tool::make('attach_upload', 'Attach an upload to a landlord, property, company expense, payout or VAT return. The same file on the same record is kept once. Files are never deleted, only archived.')
                ->scope('write:documents')->can('write')->covers('AttachmentController@store', 'ExpenseController@attach')
                ->args(['upload_id!' => S::string(), 'target_type!' => S::enum(array_keys(Uploads::TARGETS)), 'target_id!' => S::int(),
                    'type' => S::enum(['title_deed', 'management_agreement', 'dtcm_permit', 'landlord_id', 'trade_licence', 'supplier_invoice', 'payout_proof', 'vat_acknowledgment', 'vat_payment_proof', 'vat_adjustment', 'owner_correspondence', 'other'], 'Defaults from the upload\'s purpose')])
                ->handle(function (array $a) {
                    $uploads = app(Uploads::class);
                    $attachment = $uploads->attach($uploads->find($a['upload_id']), $a['target_type'], (int) $a['target_id'], $a['type'] ?? null);

                    return Result::ok($attachment, $attachment->wasRecentlyCreated ? "Attached to {$a['target_type']} #{$a['target_id']}." : 'This file was already attached there; the existing copy was kept.');
                }),

            Tool::make('extract_document', 'Read an uploaded supplier invoice, receipt or title deed and propose fields with a confidence from 0 to 1. Nothing is saved: check the fields, then call apply_extraction (or book_company_expense_from_upload).')
                ->scope('write:documents')
                ->args(['upload_id!' => S::string()])
                ->handle(function (array $a) {
                    $upload = app(Uploads::class)->find($a['upload_id']);
                    $extraction = app(DocumentExtractor::class)->extract($upload);
                    $upload->update(['extraction' => $extraction]);

                    $note = match ($extraction['method']) {
                        'ai' => 'Read by AI.',
                        'text_patterns' => 'Read from the text in the file (AI reading is off). Check every field.',
                        default => 'No text could be read from this file (AI reading is off): enter the fields yourself.',
                    };

                    return Result::ok($extraction + ['upload_id' => $upload->uuid, 'duplicates' => app(Uploads::class)->existingAttachments($upload)],
                        count($extraction['fields']).' field(s) proposed. '.$note);
                }),

            Tool::make('apply_extraction', 'Save checked fields from a supplier invoice or receipt upload as a company expense (draft, or posted if post is true). Other documents are attached with attach_upload and their fields set with upsert_landlord / upsert_property.')
                ->scope('write:finance')->can('manage-expenses')->confirm(fn (array $a) => (bool) ($a['post'] ?? false))
                ->args(ExpenseTools::fromUploadArgs())
                ->handle(fn (array $a, Call $call) => ExpenseTools::bookFromUpload($a, $call)),
        ];
    }

    private static function describe(McpUpload $upload): array
    {
        return [
            'upload_id' => $upload->uuid, 'status' => $upload->status, 'purpose' => $upload->purpose, 'filename' => $upload->original_name,
            'mime' => $upload->mime, 'size' => $upload->size, 'sha256' => $upload->sha256, 'attachment_id' => $upload->attachment_id,
            'already_stored_as' => $upload->sha256 ? app(Uploads::class)->existingAttachments($upload) : [],
            'extraction' => $upload->extraction,
        ];
    }
}
