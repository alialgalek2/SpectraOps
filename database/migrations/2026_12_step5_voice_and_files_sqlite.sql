-- Step 5: Bidirectional Cloud Voice & Cloud File Rearrangement (SQLite)

CREATE TABLE IF NOT EXISTS ai_commander_files (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    original_name TEXT NOT NULL,
    stored_path TEXT NOT NULL,
    organized_path TEXT NULL,
    logical_folder TEXT NOT NULL DEFAULT 'inbox',
    mime_type TEXT NOT NULL,
    file_size_bytes INTEGER NOT NULL DEFAULT 0,
    sha256_hash TEXT NOT NULL,
    extracted_summary TEXT NULL,
    extracted_preview TEXT NULL,
    ai_tags_json TEXT NULL,
    status TEXT NOT NULL DEFAULT 'uploaded' CHECK(status IN ('uploaded','processed','rearranged','archived')),
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_cmd_files_folder ON ai_commander_files(logical_folder, status);

CREATE TABLE IF NOT EXISTS ai_voice_transcripts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    session_id INTEGER NULL,
    source_channel TEXT NOT NULL DEFAULT 'web_console' CHECK(source_channel IN ('web_console','android_app')),
    audio_mime TEXT NOT NULL,
    language_hint TEXT NULL,
    transcript_text TEXT NOT NULL,
    duration_sec REAL NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_voice_sess ON ai_voice_transcripts(session_id, id);

INSERT OR IGNORE INTO ai_commander_policies (tool_name, autonomy_mode, description)
VALUES
('list_uploaded_files', 'auto_execute', 'List uploaded and rearranged files in the Commander cloud vault'),
('rearrange_commander_files', 'auto_execute', 'Reorganize, rename, and group uploaded files into structured cloud folders'),
('export_transformed_file', 'auto_execute', 'Generate and export a transformed CSV, JSON, or Markdown artifact');
