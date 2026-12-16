<?php

return [
    'invalid_transition' => 'Cannot move the project from ":from" to ":to".',
    'note_required' => 'A reason is required for this action.',
    'transition_forbidden' => 'You are not allowed to perform this action.',
    'not_yours' => 'This project belongs to another project manager.',
    'system_transition_only' => 'This action is performed automatically by the system.',
    'actor_required' => 'This action requires an authenticated user.',
    'publish_requires_source' => 'The project cannot be published without at least one work file.',
    'edit_draft_only' => 'Core project data can only be edited while in draft.',
    'source_upload_draft_only' => 'Work files can only be added while in draft.',
    'file_delete_draft_only' => 'Files can only be deleted while in draft.',
    'delete_after_claim' => 'A project a translator has claimed cannot be deleted: their time and delivery are recorded against it. Cancel it instead.',
    'manual_count_not_applicable' => 'Manual counting is only available for files that could not be counted automatically.',
    'merge_retry_not_applicable' => 'The merge can only be retried on approved projects whose final file has not been issued.',
    'final_file_missing' => 'This project has no final file yet.',

    // Asking the client for a document (identity papers or supporting material)
    'document_request_settled' => 'Documents cannot be requested once the project is closed.',
    'document_request_duplicate' => 'An open request for this document already exists on that file.',
    'document_request_closed' => 'This request is no longer open.',
    'document_request_cancelled' => 'The document request was cancelled.',
    'document_supplied' => 'The document was uploaded and sent to the office.',
    'document_request_not_fulfilled' => 'A replacement can only be asked for once a document has arrived.',
    'document_request_already_client' => 'This request is already addressed to the client.',
    'document_request_no_client' => 'This project has no client to forward the request to.',
    'document_delete_settled' => 'Documents cannot be deleted once the project is closed.',
    'document_deleted' => 'The document was deleted; you can upload another.',
    // The client sending files without being asked (2026-09-13)
    'client_files_uploaded' => 'Your files have reached the office.',
    'client_upload_settled' => 'This project is completed or cancelled, so no more files can be added to it.',
    'client_project_submitted' => 'Project :code has reached the office; our team will review it before work starts.',
    'client_source_draft_only' => 'The files to translate can only be changed before the office confirms the project. Send anything else as an additional document.',
    // A project the client adds from their own account (2026-09-19)
    'client_attributes' => [
        'title' => 'project name',
        'deadline_at' => 'requested date',
        'instructions' => 'notes for the office',
    ],
    'document_kind' => [
        'identity' => 'Proof of identity',
        'supporting' => 'Supporting document',
    ],
    'status' => [
        'draft' => 'Draft',
        'available' => 'Available',
        'claimed' => 'In progress',
        'delivered' => 'Delivered',
        'in_review' => 'In review',
        'revision_requested' => 'Revision requested',
        'approved' => 'Approved',
        'completed' => 'Completed',
        'archived' => 'Archived',
        'cancelled' => 'Cancelled',
    ],

    'revision_attachment' => 'attachment',

    // Per-file certification (2026-11-14) — see App\Support\FileCertification.
    'invalid_pages' => 'Invalid pages — use all, first, last, or page numbers such as 1-3, 5.',
    'certification_incomplete' => 'Choose what every delivered file carries (letterhead, seal, or both) before approving.',
    'typography_unsupported' => 'The font and size can only be changed in Word files (docx); “:file” is not one.',
    'typography_font_missing' => 'The font “:font” chosen for “:file” is no longer available. Upload it again or choose another in the preview.',
    'typography_failed' => 'The font or size of “:file” could not be changed. Save it again from Word and retry, or keep its own font.',

    // Notes to the translator holding the file (2026-11-25).
    'note' => 'note',
    'note_no_translator' => 'No translator is working on this file now — notes can be sent between claiming and delivery.',
];
