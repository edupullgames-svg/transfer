-- Migration 012: Remove same-school matches using the AUTHORITATIVE school (v3.3.1)
--
-- ROOT CAUSE (follow-up to migration 011):
--   Migration 011 only compared the two educators' school as recorded on their
--   transfer_requests row. That field is frequently NULL or stale, so colleagues who
--   actually work at the SAME school still slipped through and were stored as matches.
--
--   The real source of truth for where an educator currently works lives on the
--   profiles / users record (current_school_id). UnifiedMatchingEngine.php now resolves
--   the authoritative school from those records before applying the same-school
--   exclusion. This migration purges any legacy rows that share that authoritative
--   school but were missed by migration 011.
--
-- NOTE: matching within the same REGION (different schools) is still allowed and is
--       NOT touched by this migration - we only remove SAME SCHOOL pairs.
--
-- Safe to run multiple times.

-- Preview how many additional same-school matches will be removed (optional)
SELECT COUNT(*) AS authoritative_same_school_matches_to_remove
FROM match_scores ms
JOIN (
    SELECT u.id AS user_id,
           COALESCE(p.current_school_id, u.current_school_id) AS school_id
    FROM users u
    LEFT JOIN profiles p ON p.user_id = u.id
) ua ON ua.user_id = ms.user_a_id
JOIN (
    SELECT u.id AS user_id,
           COALESCE(p.current_school_id, u.current_school_id) AS school_id
    FROM users u
    LEFT JOIN profiles p ON p.user_id = u.id
) ub ON ub.user_id = ms.user_b_id
WHERE ua.school_id IS NOT NULL
  AND ub.school_id IS NOT NULL
  AND ua.school_id = ub.school_id;

-- Delete same-school matches based on the authoritative school
DELETE ms
FROM match_scores ms
JOIN (
    SELECT u.id AS user_id,
           COALESCE(p.current_school_id, u.current_school_id) AS school_id
    FROM users u
    LEFT JOIN profiles p ON p.user_id = u.id
) ua ON ua.user_id = ms.user_a_id
JOIN (
    SELECT u.id AS user_id,
           COALESCE(p.current_school_id, u.current_school_id) AS school_id
    FROM users u
    LEFT JOIN profiles p ON p.user_id = u.id
) ub ON ub.user_id = ms.user_b_id
WHERE ua.school_id IS NOT NULL
  AND ub.school_id IS NOT NULL
  AND ua.school_id = ub.school_id;
