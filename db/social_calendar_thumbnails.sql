-- Add optional cover-image URLs to an existing calendar. Safe to run again.
SET @sc_thumbnail_sql = IF(
    EXISTS(SELECT 1 FROM information_schema.columns WHERE table_schema = DATABASE()
        AND table_name = 'social_calendar_posts' AND column_name = 'thumbnail_url'),
    'SELECT 1',
    'ALTER TABLE social_calendar_posts ADD COLUMN thumbnail_url VARCHAR(2000) NOT NULL DEFAULT '''' AFTER published_url'
);
PREPARE sc_thumbnail_statement FROM @sc_thumbnail_sql;
EXECUTE sc_thumbnail_statement;
DEALLOCATE PREPARE sc_thumbnail_statement;
