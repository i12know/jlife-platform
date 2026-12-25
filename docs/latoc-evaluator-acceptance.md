# LATOC evaluation: acceptance script

For someone outside the project who tries the portable ZIP on their own server.
Use only the ZIP and its `OPERATOR-GUIDE.md`. If you need help that is not in
the guide, that is a finding: write it down before asking.

Use made-up people and addresses you control. Don't invite real participants,
and don't put names, addresses, keys, invitation links or backups in your report.

**Before you start:** the file name must not contain `UNAPPROVED-TEST`. If it
does, stop: that build is not cleared for you.

For each step write **pass**, **fail** or **unclear**, the time it took, and any
place where you had to guess.

| # | Do this | Pass means |
|---|---|---|
| 1 | Check the ZIP and `SHA256SUMS` (guide step 1). | Both checksums match. |
| 2 | Read `CONTENT-NOTICE.md`. | You can say what you may and may not reuse. |
| 3 | Fetch WordPress and WP-CLI (step 2). | Both checksums match. |
| 4 | Run `preflight` with one deliberate mistake, such as a wrong `manifest_sha256`. | It says `Refused:` and nothing is written. |
| 5 | Correct it; run `install`, then `verify`. | Both finish; `Invitation key: ready` with an 8-character id. |
| 6 | Run `install` again. | It says nothing changed; the key id is the same. |
| 7 | Open the site over HTTPS on a phone, in English and Vietnamese. | No warning; no broken page. |
| 8 | Open a reading page in English and follow a passage link. | The King James Version opens on Bible Gateway. No "could not be loaded" message. |
| 9 | Open the same page in Vietnamese. | Kinh Thánh 1925 text on the page. |
| 10 | Ask for a sign-in code before setting up email. | No email arrives. |
| 11 | Set up your own SMTP account with two approved test addresses. | Codes reach those two and no other address. |
| 12 | Create a test campaign, join from both addresses, start a group, write a reflection. | Both people see what they should, and only that. |
| 13 | If you have your own API.Bible key: save, test, replace and remove it. | The key is never shown again after saving. |
| 14 | Run `backup`. Find where the secrets are. | You can say who could read this backup and where you would keep it. |
| 15 | `restore` it into a second, empty installation. | The data is there. Old invitations don't work and the provider key must be entered again, as the guide says. |
| 16 | Delete the first site and its database, then `recover` it from the backup as the guide describes. | The key id is the same, an earlier invitation still works, and you had to sign in again. |
| 17 | If you were given two versions: upgrade from the older to the newer. | Data, invitations and the key id are unchanged. |
| 18 | Remove the test site. | You know everything that has to be deleted, including backups. |

At the end, answer in a sentence or two each:

1. Could you run this for a year without the project's help? What would stop you?
2. Which step would you not trust yourself to do again under pressure?
3. What did you expect to find in the guide and didn't?

Report the package version and `application_commit` from `RELEASE.json`, your
PHP, database and web server versions, and the results table.
