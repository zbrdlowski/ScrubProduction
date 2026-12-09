-- Existing calendars: allow undated tasks. Safe to run again; existing posts keep their dates.
ALTER TABLE social_calendar_posts MODIFY publish_date DATE NULL DEFAULT NULL;
