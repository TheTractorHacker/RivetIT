<?php
declare(strict_types=1);

/* IT-DS-94: the stored extension of an upload comes from the detected content type, never from the client's file name. */

if (!function_exists('contractDocumentExtension')) {
    /** Fixed extension for an allowed contract document MIME type, or null when the type is not allowed. */
    function contractDocumentExtension(string $mime): ?string
    {
        static $map = [
            'application/pdf'    => 'pdf',
            'application/msword' => 'doc',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
            'image/png'          => 'png',
            'image/jpeg'         => 'jpg',
            'text/plain'         => 'txt',
        ];

        return $map[$mime] ?? null;
    }
}
