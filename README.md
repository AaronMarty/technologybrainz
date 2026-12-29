# Technology Brainz website

Static website for [technologybrainz.com](https://technologybrainz.com/). Plain HTML, CSS and JavaScript, no framework.

## File structure

```
index.html, about.html, services.html, ...   Main pages
services/<group>/index.html                   Service group pages (ai, software, cms, seo, design)
services/<group>/<service>.html               Single service pages
portfolio/<project>.html                      Portfolio case studies
blog/<article>.html                           Blog articles
css/                                          Stylesheets (see below)
js/main.js                                    Site interactions (menus, tabs, FAQ, filters)
fonts/                                        Self-hosted web fonts (woff2)
images/                                       Logo, favicons, photos (.webp) and social preview images (images/og)
sitemap.xml, robots.txt                       For search engines
```

## CSS

| File | What it holds |
| --- | --- |
| `variables.css` | Design tokens: every colour, font and gradient. Change a value here and it updates everywhere. |
| `fonts.css` | `@font-face` rules for the self-hosted fonts. |
| `style.css` | Base and component styles (buttons, cards, tabs, animations), in `@layer base`. |
| `sections.css` | Header, footer, mega menu and home page sections. |
| `pages.css` | Inner page components (services, portfolio, case studies, blog, careers, FAQ, contact). |
| `responsive.css` | Phone and tablet adjustments. |

Pages do not load these files directly. Every page loads one minified bundle, `css/site.min.css`, built from `css/site.css` (which imports the files above in order). One shared file means the browser downloads it once and reuses it on every page. Pages also load `js/main.min.js`, built from `js/main.js`.

## After editing CSS or JS

Rebuild the minified files, then commit both the source and the `.min` files:

```
npm install      # first time only
npm run build
```

## Updating the live site

Every merge into `main` goes straight to [technologybrainz.com](https://technologybrainz.com/). Work on a branch and open a
pull request. `.github/workflows/deploy.yml` then:

1. checks every PHP file, starts the site and opens every page, also on each pull request,
2. uploads the changed files, only after a merge,
3. opens every page of the live site, and checks that private files are blocked and the admin panel has its settings.

It stops at the first failure. To undo an update, revert it on `main`.

- **The key:** the repository secret `DEPLOY_KEY` can only upload to this site's folder.
- **Never uploaded, replaced or deleted:** `config.php`, `.well-known`, the server's logs, its `AGENTS.md` and `CLAUDE.md`
  (a note that sends AI agents to this repository), and the files that only
  developers need. The list is in the workflow.
- **Don't change files on the server by hand.** The next update puts the version from `main` back, and deletes files that
  are not in the repository.

## Images

Photos are WebP. The `.jpg` copies that remain are used only for social sharing previews (`og:image`) and structured data.

## Forms, database and admin panel

The home page, contact page and careers forms post to `form-handler.php`, which:
1. saves the submission (and the CV, for applications) in the MySQL database,
2. emails it to the address in `config.php` (hr@technologybrainz.com) with the CV attached
   and a link to the submission in the admin panel.

A submission counts as received if either step works, so nothing is lost when one of them fails.
The success and error messages appear inside the form card.

If the email fails, the team gets a short alert without the visitor's details. It is sent by the server itself and not
through the SMTP account, so a wrong SMTP password can't stop it. `alert_to` in `config.php` sets who gets it.

**How long messages are kept:** submissions for 12 months and CVs for 6. `includes/clean-up.php` deletes older ones from the
database, run by a daily cron job (cPanel > Cron Jobs). The admin panel (Settings) changes the periods, turns the job on or
off, shows its last run, and warns when the job stops or the privacy policy names other periods. Copies in the email inbox are not deleted, so someone has to clear those by hand.

Files: `config.php` (all settings, on the server only), `config.example.php` (the same without passwords), `form-handler.php`, `includes/` (mailer, database, migrations,
admin helpers) and `admin/` (the panel at yourdomain.com/admin/).

### Setting up on the live server (PHP 7.4+ and MySQL/MariaDB)

1. **Settings:** copy `config.example.php` to `config.php` on the server. The next steps fill it in.
2. **Database:** in cPanel > MySQL Databases, create a database and a user, and give the user
   ALL PRIVILEGES on it. Put the names and password in the `db` section of `config.php`.
   You never create tables by hand: the migration system creates and updates them on the
   first request (see `includes/migrations/README.md`).
3. **Email:** fill in the `smtp` section (host, port, encryption, username, password) from your
   email provider. Keep `mail_from` on your own domain.
4. **Admin login:** set `admin.username` and `admin.password`. For a safer password, store a hash:
   `php -r "echo password_hash('your-password', PASSWORD_DEFAULT);"`
5. **Time zone:** set `timezone` (default Asia/Karachi).
6. Send a test from the contact and careers pages, then check yourdomain.com/admin/.
   If something fails, set `'debug' => true` briefly to see the reason, then back to `false`.

**Never commit real passwords. This repository is public.** Git ignores `config.php`. When a setting is added, put it in
`config.example.php` without its secret value, and in `config.php` on the server.

**Large CVs:** CVs are stored in the database, which limits the size of one query
(`max_allowed_packet`, usually 16 MB or more on hosting). If a CV is larger than the limit, it is
still emailed and the admin panel says why it wasn't stored.

The admin panel: summary cards, search and filters, read/unread, CV download, reply by email,
delete (with the CV), CSV export, sign-in lockout after 5 wrong passwords in 15 minutes, and
automatic sign-out after 2 hours of inactivity.

`.htaccess` serves the clean URLs on Apache/cPanel and blocks public access to `config.php`
and `includes/`. The forms and admin panel do not work on GitHub Pages, which cannot run PHP.
