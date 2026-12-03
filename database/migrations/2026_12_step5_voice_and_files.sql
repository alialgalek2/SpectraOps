-- Step 5: Bidirectional Cloud Voice & Cloud File Rearrangement (MySQL)

CREATE TABLE IF NOT EXISTS ai_commander_files (
    id INT AUTO_INCREMENT PRIMARY KEY,
    original_name VARCHAR(255) NOT NULL,
    stored_path VARCHAR(500) NOT NULL,
    organized_path VARCHAR(500) NULL,
    logical_folder VARCHAR(160) NOT NULL DEFAULT 'inbox',
    mime_type VARCHAR(120) NOT NULL,
    file_size_bytes BIGINT NOT NULL DEFAULT 0,
    sha256_hash VARCHAR(128) NOT NULL,
    extracted_summary TEXT NULL,
    extracted_preview LONGTEXT NULL,
    ai_tags_json JSON NULL,
    status ENUM('uploaded','processed','rearranged','archived') NOT NULL DEFAULT 'uploaded',
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_cmd_files_folder (logical_folder, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ai_voice_transcripts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    session_id INT NULL,
    source_channel ENUM('web_console','android_app') NOT NULL DEFAULT 'web_console',
    audio_mime VARCHAR(80) NOT NULL,
    language_hint VARCHAR(16) NULL,
    transcript_text TEXT NOT NULL,
    duration_sec DECIMAL(8,2) NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_voice_sess (session_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO ai_commander_policies (tool_name, autonomy_mode, description)
VALUES
('list_uploaded_files', 'auto_execute', 'List uploaded and rearranged files in the Commander cloud vault'),
('rearrange_commander_files', 'auto_execute', 'Reorganize, rename, and group uploaded files into structured cloud folders'),
('export_transformed_file', 'auto_execute', 'Generate and export a transformed CSV, JSON, or Markdown artifact');
