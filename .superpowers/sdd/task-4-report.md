
## Fix round (final review)
- pint on DocumentChecklist.php (one blank line); `pint --test` on all branch PHP files + touched tests: pass.
- New test a_photo_record_on_one_registration_beats_the_picture_there_only (DocumentChecklistRegistrationTest): picture + Photo row (copies 2, received 1) on foot only. Foot INCOMPLETE/missing 1, swim RECEIVED_SCANNED/missing 0, overall 1. Under the old rule (picture settles Photo regardless of rows) foot would read RECEIVED_SCANNED and missing 0, so it would fail.
- academic_year_taken i18n (ar/en/fr) now carries {year}; UpdateAcademicYearRequest substitutes "N/N+1". Test asserts the message; tests run in locale ar, so the Arabic text is asserted. No other reader of the key.
- Ran: php artisan test --filter="DocumentChecklist|PlayerAcademicYearTest" -> 48 passed (1674 assertions); npm run i18n:check -> exit 0 (Activity dynamic-key noise only).
