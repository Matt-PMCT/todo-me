# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added
- Task cards show their tags, and the edit window can add and remove them (Issue #218)
- Change password form in Settings
- Optional encrypted storage for passwords with Symfony's secrets vault (see `docs/SECRETS.md`)
- Daily summary email of tasks due today and overdue, at a time each user chooses (Issue #125)
- MCP server with 16 tools, for local (stdio) and remote (HTTP) AI assistants including claude.ai (Issue #124)
- API token scopes (`read`, `write`, `delete`, `*`) are enforced, with a permissions picker in Settings
- Daily database backups kept for 30 days, and a restore that leaves the current database alone if the backup is bad
- Task deadline time support via API (`dueTime` field in HH:MM format)
- Time picker in task edit modal
- Time-aware overdue detection (tasks due today with past time show as overdue)

- Phase 11: Two-Factor Authentication
  - TOTP-based 2FA with authenticator app support
  - Backup codes for account recovery (10 single-use codes)
  - Challenge token flow for 2FA login
  - Email-based 2FA recovery

- Phase 9: Documentation & Deployment
  - Comprehensive README with Quick Start guide
  - CONTRIBUTING.md with development guidelines
  - OpenAPI documentation for all API endpoints
  - AI agent integration guide with examples
  - Health check endpoint
  - GDPR compliance features (data export, account deletion)
  - Security hardening documentation
  - Production deployment scripts

### Security
- Changing or resetting a password now ends all other logins, on the web and the API. A reset also deletes named API tokens
- Revoking a session through the API really ends it, and Settings has a button to sign out all other devices
- Creating an API token requires the current password
- The web login asks for the two-factor code, as the API already did, and code guesses are limited
- Web logins are limited like API logins, and wrong passwords there count toward the account lockout. Using the API no longer resets the count, and a lock sends one email instead of many
- Registration is off by default after the first account (`REGISTRATION_ENABLED`), new accounts get a verification email, and unverified addresses get no notification emails
- Visitors can no longer fake their IP address to avoid limits (`SYMFONY_TRUSTED_PROXIES`)
- Port 8083 is reachable only from the server itself unless `WEB_BIND` says otherwise
- API logins are no longer stored in the session, so a revoked token stops working immediately and CSRF checks can't be skipped
- The remote MCP server requires the caller's own API token

### Changed
- Emails match the app's design, including dark mode
- Reminders are sent directly by a cron job instead of through a message queue, which never worked. Due soon alerts are only for tasks with a due time, and wait until quiet hours end

### Fixed
- Clicking a tag shows only its tasks, and the list's filter panel has a tag filter (Issue #218)
- The Recurring filter works, no longer starts on "Non-recurring only", and applying filters keeps the chosen sort order (Issue #219)
- Pages no longer reload while you type, or after five quiet minutes. A change from elsewhere waits until you finish (Issue #216)
- Menus on task cards are no longer cut off after touching a card on a phone, or hidden behind the next card on the Completed page (Issue #217)
- The web UI works over plain HTTP on a local network address (Issue #214)
- The stylesheet is built from the current code on every deploy instead of coming from an outdated file in git. Browsers get the new one right away, and overdue colors that were missing now show
- The deploy script stops and says so when a migration, a container or the final health check fails, instead of reporting success
- `deployment-check.sh` no longer reports "All migrations are applied" when it couldn't check, and no longer stops at its first warning
- Completing a repeating task on the website, or with a general update, creates the next one instead of ending the series
- Completing a repeating task twice, or on two devices at once, no longer creates duplicates. Reopening it removes the next one unless you edited it
- Undo no longer deletes the next repeating task if you edited it, and batch undo removes it if you didn't
- The next task of a repeating subtask stays under the same parent
- Undoing a delete brings back subtasks, the parent, the repeating series and the original IDs. The website now offers Undo after deleting a task
- A change reported as failed in a batch is no longer partly saved, and batch undo covers only what succeeded
- Clearing a due date or project through MCP works instead of setting today's date or failing
- Empty or impossible dates and empty IDs are rejected instead of becoming another date or a server error
- Filtering by a tag no longer hides a task's other tags
- Data export no longer fails when you have a saved filter
- Two-factor setup in Settings works again, and the recovery email links to a page that exists (Issues #202, #215)
- Due dates follow the user's calendar everywhere (Issues #123, #125): tasks due today no longer show as overdue west of UTC, "Due Today" and the quick date buttons no longer jump a day in the evening, and reminders use each user's date, timezone and due time
- Recurring tasks: "every!" rules count from the user's completion date, "until March 1" no longer moves to next year when completed late, changing a rule removes its old end date, and the next task keeps its due time
- TOTP secrets now encrypted at rest using AES-256-GCM (Issue #54)
- Task status changes now use AJAX without page refresh (Issue #59)
- Project edit functionality via modal dialog (Issue #46)
- Search results for projects now navigate to filtered task list (Issue #46)
- Removed fragile string replacement for project URLs (Issue #46)
- Priority badges now use semantic P1-P5 labels with color-coded styling
- Timezone selector Alpine.js scope issue in account settings
- Authorization headers added to all settings page API calls
- Subtask button made more prominent with indigo styling
- API now accepts both 'project' and 'projectId' parameters for backwards compatibility
- 2FA setup modal UI fully implemented with QR code and backup codes
- APP_SECRET validation added for production security
- Email addresses now hashed in authentication logs for privacy
- CLAUDE.md migration rollback command corrected
- Task filter views now use dedicated routes

## [0.8.0] - 2026-01-24

### Added
- Phase 8: Polish & Testing
  - Comprehensive test suite with functional and unit tests
  - Full-text search with PostgreSQL tsvector
  - Response caching for list endpoints
  - Input sanitization
  - Performance optimizations

### Fixed
- Duplicate database indexes
- FTS test reliability
- Due time serialization for tasks

## [0.7.0] - 2026-01-23

### Added
- Phase 7: Recurring Tasks
  - Daily, weekly, monthly, and yearly recurrence patterns
  - Natural language recurrence parsing ("every Monday", "daily at 9am")
  - Recurrence chain tracking
  - Complete recurring task forever option
  - Recurring task history view

### Fixed
- FTS test edge cases
- Due time serialization consistency
- Toast notification reload behavior

## [0.6.0] - 2026-01-22

### Added
- Phase 6: Advanced Task Features
  - Subtasks with parent-child relationships
  - Task templates
  - Batch operations API
  - Task reordering with drag-and-drop
  - Keyboard shortcuts for common actions

## [0.5.0] - 2026-01-21

### Added
- Phase 5: Saved Filters & Views
  - Saved filters with custom names
  - Today view (due today + overdue)
  - Upcoming view (next 7 days)
  - Overdue view
  - No date view
  - Completed tasks view

## [0.4.0] - 2026-01-20

### Added
- Phase 4: Natural Language Processing
  - Natural language task creation
  - Date parsing ("tomorrow", "next Monday", "Jan 15")
  - Time parsing ("at 3pm", "at 14:30")
  - Priority extraction ("high priority", "p1")
  - Tag extraction ("#work", "#personal")
  - Project extraction ("@work", "@personal")
  - Parse preview endpoint

## [0.3.0] - 2026-01-19

### Added
- Phase 3: Projects & Tags
  - Project CRUD operations
  - Hierarchical projects (parent/child)
  - Project archiving
  - Tag CRUD operations
  - Custom tag colors
  - Task-tag associations
  - Filter tasks by project and tags

## [0.2.0] - 2026-01-18

### Added
- Phase 2: Task Enhancements
  - Task priorities (1-5 scale)
  - Due dates with time support
  - Task status workflow (pending, in_progress, completed)
  - Undo support for task updates and deletions
  - Advanced filtering (status, priority, date range)
  - Sorting options
  - Pagination

## [0.1.0] - 2026-01-17

### Added
- Phase 1: Foundation
  - User registration and authentication
  - API token authentication (Bearer and X-API-Key)
  - Token refresh and revocation
  - Basic task CRUD operations
  - PostgreSQL database with Doctrine ORM
  - Redis for caching and undo tokens
  - Docker Compose development environment
  - Rate limiting for API endpoints
  - Consistent JSON API response format
