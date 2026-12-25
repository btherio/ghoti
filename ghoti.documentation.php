<?php
/*
 * Administrator documentation. Kept separate from ghoti.async.php so the
 * complete guide can grow without burying the request and page-management
 * code. The guide is static trusted markup and is only returned to admins.
 */

function printDocumentation(){
	if(!ghoti_require_admin()){ return "<p>Admin access required.</p>"; }
	return ghoti_documentation_html();
}

function ghoti_documentation_html(){
	$version = htmlspecialchars(trim((string)@file_get_contents(__DIR__.'/VERSION')), ENT_QUOTES, 'UTF-8');
	if($version === ''){ $version = 'current'; }
	$vhostsState = ghoti::$enableVhosts ? 'Enabled on this site' : 'Optional module, currently disabled';
	$storeState = ghoti::$enableStore ? 'Enabled on this site' : 'Optional module, currently disabled';
	$bpongState = ghoti::$enableBpong ? 'Enabled on this site' : 'Optional module, currently disabled';
	$boardsState = ghoti::$enableBoards ? 'Enabled on this site' : 'Optional module, currently disabled';

	return <<<HTML
<section id="ghotiDocumentation" class="ghotiAdminPanel">
  <header class="ghotiDocsHero">
    <div>
      <span class="ghotiDocsKicker">GhotiCMS {$version}</span>
      <h1>Documentation</h1>
      <p>Install the CMS securely, publish your first page, and run every built-in tool with confidence.</p>
    </div>
    <div class="ghotiDocsHeroMark" aria-hidden="true">G</div>
  </header>

  <div class="ghotiDocsLayout">
    <nav class="ghotiDocsNav" aria-label="Documentation sections">
      <strong>On this page</strong>
      <a href="#docs-quick-start">Quick start</a>
      <a href="#docs-install">Installation</a>
      <a href="#docs-first-run">First-run setup</a>
      <a href="#docs-pages">Pages &amp; content</a>
      <a href="#docs-features">Site tools</a>
      <a href="#docs-accounts">Users &amp; access</a>
      <a href="#docs-operations">Operations &amp; security</a>
      <a href="#docs-troubleshooting">Troubleshooting</a>
    </nav>

    <div class="ghotiDocsGuide">
      <section id="docs-quick-start" class="ghotiGuideSection ghotiGuideLead">
        <span class="ghotiGuideNumber">01</span>
        <div>
          <h2>Quick start</h2>
          <p>For an existing installation, the normal publishing loop is simple:</p>
          <ol class="ghotiGuideSteps">
            <li><span>1</span><div><strong>Open the workspace</strong><p>Sign in as an administrator and open the Workspace menu.</p></div></li>
            <li><span>2</span><div><strong>Set the site identity</strong><p>Choose the title, theme, header image, background image, and visitor options in <b>Site Settings</b>. The published privacy contact is the administrator account&rsquo;s own e-mail address.</p></div></li>
            <li><span>3</span><div><strong>Create and arrange pages</strong><p>Use <b>Pages</b> to add pages, choose the home page, set menu order, and control the audience.</p></div></li>
            <li><span>4</span><div><strong>Publish content</strong><p>Open a page, select Edit, compose in Visual mode, check Preview, then select <b>Save &amp; publish</b>.</p></div></li>
          </ol>
          <div class="ghotiGuideCallout"><strong>Contextual tips are optional.</strong> Turn the expandable “How to” panels on or off under Site Settings → Admin experience. This full guide is always available.</div>
        </div>
      </section>

      <section id="docs-install" class="ghotiGuideSection">
        <span class="ghotiGuideNumber">02</span>
        <div>
          <h2>Installation</h2>
          <h3>Requirements</h3>
          <ul class="ghotiGuideChecklist">
            <li>Apache or another PHP-capable web server, with HTTPS for production</li>
            <li>PHP 8.1 or newer with DOM, fileinfo, mbstring, XML, and your database extension (pdo_mysql, pdo_sqlite, or mongodb)</li>
            <li>MySQL/MariaDB, internal SQLite on local disk, or MongoDB 5.0+ running as a replica set</li>
            <li>Write access for the PHP service account to Ghoti’s runtime files and upload directory</li>
            <li>Optional: ImageMagick for HEIC, TIFF, and BMP gallery conversion; a local or remote SMTP relay for mail</li>
          </ul>

          <h3>1. Place the application</h3>
          <p>Copy or clone the repository into the intended web directory. Point the virtual host at this directory, allow the bundled <code>.htaccess</code> rules when using Apache, and deny direct access to hidden files and local configuration at the server or proxy layer. Keep the Git checkout, local database credentials, and logs out of public directory listings.</p>

          <h3>2. Choose a database</h3>
          <p>For internal SQLite, enable <code>pdo_sqlite</code> and open the fresh installation in your browser. For MongoDB, prepare a replica set and enable the PHP <code>mongodb</code> extension.</p>
          <p>For MySQL/MariaDB, create an empty UTF-8 database and a dedicated account. Ghoti provisions its module tables on first use and may add columns during upgrades, so the account needs normal data permissions plus <code>CREATE</code> and <code>ALTER</code> on this database. Do not grant global or administrative database privileges.</p>
          <pre><code>CREATE DATABASE ghoti CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'ghoti'@'localhost' IDENTIFIED BY 'use-a-unique-secret';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX
  ON ghoti.* TO 'ghoti'@'localhost';</code></pre>

          <h3>3. Configure the connection</h3>
          <p>Select <code>mysql</code>, <code>sqlite</code>, or <code>mongodb</code> with <code>GHOTI_DB_DRIVER</code>. Explicit environment variables override the untracked local config. Switching provider opens a separate database and does not migrate existing data. Use environment variables for managed deployments: <code>GHOTI_DB_HOST</code>, <code>GHOTI_DB_PORT</code>, <code>GHOTI_DB_NAME</code>, <code>GHOTI_DB_USER</code>, <code>GHOTI_DB_PASSWORD</code>, and optionally <code>GHOTI_DB_CHARSET</code>. Alternatively, create the ignored <code>db.config.local.php</code> file beside <code>db.config.php</code>. Never commit a database password.</p>
          <p>Internal SQLite needs <code>pdo_sqlite</code> and stores data under <code>.ghoti-data/</code> by default; use <code>GHOTI_DB_SQLITE_PATH</code> for an absolute path outside the document root. Use local disk and deny HTTP access to this directory. MongoDB needs the PHP <code>mongodb</code> extension and accepts <code>GHOTI_DB_AUTH_SOURCE</code> (default <code>admin</code>) and <code>GHOTI_DB_REPLICA_SET</code>. TLS is enabled by default; use <code>GHOTI_DB_TLS_CA_FILE</code> for the CA certificate path on the PHP host. A replica set, including a single-node one, is required for transactions and account locks. See <code>docs/database-providers.md</code> for examples and requirements.</p>
          <h3>4. Prepare writable paths</h3>
          <p>The PHP service account must be able to maintain <code>ghoti.settings.json</code>, <code>ghoti.log</code>, <code>db.provisioned.json</code>, <code>critical-alerts.json</code> (and the alert history beside it, <code>critical-alerts.pending.json</code> and <code>critical-alerts.history.json</code>), <code>login.throttle.json</code>, and <code>files/gallery/</code>. Browser setup needs write access to the installation directory to create <code>db.config.local.php</code> and <code>.ghoti-data/</code>. Keep the SQLite data directory writable by PHP after setup.</p>

          <h3>5. Serve securely</h3>
          <p>Enable HTTPS, keep PHP error display off in production, and ensure the web server honors the root access-control rules. Login session cookie names are scoped automatically to the installation directory, so separate Ghoti installations on one host use separate cookies. Moving an installation changes its cookie name and requires a new sign-in. For password-reset links, set <code>GHOTI_PUBLIC_URL</code> to the public HTTPS base URL, such as <code>https://example.com/ghoti</code>.</p>
        </div>
      </section>

      <section id="docs-first-run" class="ghotiGuideSection">
        <span class="ghotiGuideNumber">03</span>
        <div>
          <h2>First-run setup</h2>
          <p>Open the URL of a fresh Ghoti directory. Enter the first administrator’s username, email, and password, then select <b>Create site</b>. Ghoti sets up SQLite and opens sign-in. Complete setup before sharing the URL.</p>
          <p>To set up SQLite from the shell, run <code>php bin/create-admin.php --sqlite admin admin@example.com</code> from the fresh Ghoti directory as the PHP service account.</p>
          <p>For a managed database already configured through the environment or a local file, create the first administrator with <code>php bin/create-admin.php USERNAME EMAIL</code>. After signing in, review your Site Settings before publishing.</p>
          <div class="ghotiGuideCards">
            <article><strong>Identity</strong><p>Site title, theme, header image, and home page.</p></article>
            <article><strong>Access</strong><p>Registration, login visibility, page audiences, and admin roles.</p></article>
            <article><strong>Privacy</strong><p>Operator name, public contact, region, and analytics consent behavior.</p></article>
            <article><strong>Recovery</strong><p>SMTP settings and the public URL used in password-reset links.</p></article>
          </div>
          <div class="ghotiGuideCallout ghotiGuideCalloutWarn"><strong>Keep registration off until you need it.</strong> New accounts are ordinary users. Promote trusted administrators from Users and keep at least one working admin account.</div>
        </div>
      </section>

      <section id="docs-pages" class="ghotiGuideSection">
        <span class="ghotiGuideNumber">04</span>
        <div>
          <h2>Pages &amp; content</h2>
          <h3>Manage the site structure</h3>
          <p>Open <b>Pages</b> to create or remove pages, drag them into navigation order, choose one public page as Home, and set each audience to Everyone or Signed-in users. The home page must remain public. After sign-in, private pages appear after the public links in the main navigation.</p>
          <h3>Use the page studio</h3>
          <p>Select a page title, then use Visual mode for everyday writing, HTML mode for precise markup, and Preview to inspect the result. The toolbar supports headings, paragraphs, emphasis, lists, quotes, code blocks, and links. <kbd>Ctrl</kbd>/<kbd>Cmd</kbd> + <kbd>S</kbd> saves. Ghoti warns before discarding unsaved work.</p>
          <p>Page HTML is filtered during preview, save, and public rendering. Safe structural and text elements, links, images, tables, classes, and accessibility labels are preserved. Scripts, event handlers, forms, embedded frames, executable URLs, and inline styles are removed.</p>
          <h3>Embed galleries</h3>
          <p>Place <code>[gallery:NAME]</code> in a page body, using the gallery’s exact slug. The gallery renders in that position and updates everywhere when its photos or videos change.</p>
          <h3>Embed links</h3>
          <p>Place <code>[links:GROUP]</code> in a page body to list every link in that group at that position. Spaces in a group name become hyphens, so <em>Field Guides</em> is <code>[links:field-guides]</code>. <strong>Links</strong> in the admin menu shows each group&rsquo;s shortcode with a Copy button.</p>
          <h3>Embed a board</h3>
          <p>Place <code>[board:NAME]</code> in a page body to put a message board or a comment section in that position. Nothing appears on a page unless you place it there. A board set to <em>Message board</em> shows a list of topics that each open into their own thread; one set to <em>Comment section</em> shows a single flat stream, which is what to put at the foot of a page you want commentable. Spaces in a board&rsquo;s shortcode name become hyphens, so <em>Trip Reports</em> is <code>[board:trip-reports]</code>. <strong>Boards</strong> in the admin menu shows each board&rsquo;s shortcode with a Copy button. Posts are stored as plain text. ($boardsState.)</p>
        </div>
      </section>

      <section id="docs-features" class="ghotiGuideSection">
        <span class="ghotiGuideNumber">05</span>
        <div>
          <h2>Site tools</h2>
          <div class="ghotiGuideFeatureList">
            <article><h3>Banners</h3><p>Add an image URL, destination URL, accessible description, and size. Banners are selected randomly by themes that display them. Use HTTPS image sources you control. The same screen chooses what fills those positions: your own banners, Google AdSense, or both drawn from one pool. AdSense needs a publisher ID, an ad slot for each size, and an <code>ads.txt</code> file at your domain root &mdash; see <code>docs/banners.md</code>.</p></article>
            <article><h3>Links</h3><p>Create links and organize them by group. The <em>default</em> group appears in the sidebar; place <code>[links:GROUP]</code> in a page body to show any group there (spaces in a group name become hyphens, so <em>Field Guides</em> is <code>[links:field-guides]</code>). Web addresses get https:// added for you, and email addresses become mailto: links. Only HTTP, HTTPS, mailto, or site-relative addresses are accepted.</p></article>
            <article><h3>Boards</h3><p>Create message boards and comment sections, then place one anywhere with <code>[board:NAME]</code>. Each board chooses its mode (a threaded message board, or one flat comment stream), who may read it (anyone, or signed-in users), and who may post (signed-in users, or moderators only); a board can also be locked read-only. Deleting a board removes its topics and posts. Per-board moderators are named in <b>Users</b>. Members can opt in to e-mail when someone posts in a thread or comment section they have posted in, under <b>Your account &rarr; Notifications</b>; it is off for everyone until they turn it on, needs working mail, and sends at most 25 notices per post. $boardsState.</p></article>
            <article><h3>Galleries</h3><p>Create a gallery, upload or link images, edit captions, reorder items, and use <b>View</b> for its standalone page. Supported camera image formats require ImageMagick conversion.</p><p>To accept contributions, select <b>Allow signed-in users to upload photos and videos</b> when creating or editing a gallery, then save. This is off by default. Signed-in members can upload JPG, PNG, GIF, WebP, AVIF, HEIC or HEIF photos and MOV, QT, M4V, MP4 or WebM videos from the gallery page or an embed. HEIC and HEIF photos are converted to JPEG using ImageMagick with HEIF support. Uploads appear publicly without review. Only administrators manage entries. Each file is limited to 12 MB or the lower PHP limit shown on the form. Members have 30 attempts per hour across galleries. Member photos require ImageMagick to remove private metadata. Videos are published as supplied; remove personal information before uploading. Use <b>Download video</b> if your browser cannot play the original codec, such as HEVC or ProRes. Turning uploads off stops new contributions without removing existing ones.</p><p>Copy MP4, MOV, QT, M4V, WebM, or Ogg video (.ogv) files into <code>files/gallery/videos/</code> on the server. In the gallery editor, enter the exact filename and select <b>Add video</b>. Visitors can play or download the video from standalone galleries and embeds. The web server serves these public files directly, with byte ranges for seeking and downloads that bypass PHP upload limits.</p></article>
            <article><h3>Files</h3><p>Browse and manage files available to the site. File management is a powerful administrator tool: limit admin access and keep secrets, backups, hidden files, and runtime state outside its editable scope.</p></article>
            <article><h3>Email appearance</h3><p>Every message the site sends &mdash; password resets, sign-in codes, order receipts, critical alerts, certificate warnings, emailed backups, the test message and admin newsletters &mdash; is rendered in the site&rsquo;s own colours and fonts, read from the active theme&rsquo;s stylesheet, with a plain-text alternative for readers that prefer it. Change the theme and the mail follows.</p></article>
            <article><h3>Mail (Site Settings)</h3><p>Under <b>Site Settings &rarr; Mail</b>. Configure a local relay or authenticated SMTP. Use STARTTLS on port 587 or implicit TLS on 465 where required, keep certificate verification enabled, then send a test message; the test button saves any changes on the tab first, and <b>Save Settings</b> saves the Mail tab along with the rest whenever something on it changed. The test goes to every administrator account &mdash; the same addresses alerts, emailed backups and password resets use &mdash; so there is no address to type in.</p></article>
            <article><h3>Email users</h3><p>Open <b>Manage Users</b>, where each account has a full-width card with labelled username and email fields, role and board details, and a separate row of actions. Press <b>email</b> beside an account to select that person in the composer below the list. Group email options below the list include <b>All users</b>, <b>Administrators only</b>, and <b>Selected users</b>. Save any address changes before composing. Write one plain-text message and send it to a single user, a selection of users, or everyone with a valid address. Each recipient gets their own copy, so nobody sees anyone else&rsquo;s address, and one rejection does not stop the rest; the result line reports how many were sent, skipped for a missing address, and failed. The message is styled with the site&rsquo;s default theme colours and fonts, read from that theme&rsquo;s stylesheet, and is also sent as plain text. Requires mail enabled under Site Settings &rarr; Mail, and sends at most 200 recipients per message.</p></article>
            <article><h3>Analytics</h3><p>Four tabs. <b>Usage data</b> covers pageviews, sessions, pages, browsers, devices and referrers; visitors are tracked only after consent, and Exclude admin views gives visitor-only numbers. <b>Errors</b> groups and counts error-like lines from this site’s own log, so a recurring fault stands out from a one-off. <b>Server logs</b> holds the raw log and the <b>Apache logs</b> analyser for the web server’s own access and error logs — see the <a href="docs/apache-log-analyzer.md" target="_blank" rel="noopener noreferrer">Apache log analyzer guide</a>. The range buttons and the CSV export scope the first two tabs. <b>Alerts</b> lists every critical alert e-mailed to administrators, by the number the e-mail carries (<code>#12</code>): what triggered it, the log events behind it with their full messages, and whether each administrator&rsquo;s copy was delivered.</p></article>
            <article><h3>Apache Vhosts</h3><p>{$vhostsState}. Enable it in Site Settings for read-only inspection. Writes require the separately installed root-owned helper, reviewed paths, a passing config test, and an explicit Allow changes setting. See the <a href="docs/vhosts-enablement.md" target="_blank" rel="noopener noreferrer">vhost enablement guide</a>.</p></article>
            <article><h3>Store</h3><p>{$storeState}. Sells physical goods, digital downloads and services (one-time, or recurring through PayPal subscriptions, for things like email or web hosting). Checkout can take <b>PayPal</b>, <b>Stripe</b> or <b>Square</b> cards, and <b>Bitcoin and other cryptocurrency</b> through NOWPayments; enable each one and enter its keys under <b>Store &rarr; Payments &amp; shipping</b>, testing in its sandbox first. Card details are collected by the provider&rsquo;s own form and never reach this server, and the site&rsquo;s content-security policy is widened only for the processors you have configured. Square also needs the site served over HTTPS. Enable the store in Site Settings and put a shop on any page with <code>[store:all]</code>. Prices are always computed on the server, and an order is only marked paid once the provider confirms the amount, currency and order reference match. Pending card or crypto payments can be re-checked with <b>Refresh payment</b> under <b>Orders</b>; there are no provider webhooks. The store follows the selected theme on laptops and phones. Set an original product price to show a sale and its saving; buyers can filter sale products and save favourites in their browser. Under <b>Promotions &amp; loyalty</b>, manage reusable percentage or fixed discount codes with minimum spend and inclusive UTC dates, a free-shipping threshold after discounts, and points earned by signed-in customers on paid merchandise. Points unlock an ongoing member discount; they are not spent. The better of a code or member reward applies. Zero shipping threshold or points rate disables the respective feature. Cancelled orders do not contribute points. The order detail offers <b>Cancel order / record external refund</b>; refund separately in PayPal, and handle any supplier cancellation or download revocation separately. Pending orders retain their quoted offers, and Spring purchases are excluded. Receipts and order details show discounts and points. See the <a href="docs/store.md" target="_blank" rel="noopener noreferrer">store guide</a>.</p></article>
            <article><h3>Pong</h3><p>{$bpongState}. Puts a playable Bitcoin Pong board on any page with <code>[bpong:game]</code>, ported from the terminal game in <code>lib/bitcoin-pong</code>. The match runs in the visitor&rsquo;s browser: nothing is submitted, no score is kept, and no sign-in is required. See the <a href="docs/bpong.md" target="_blank" rel="noopener noreferrer">pong guide</a>.</p></article>
            <article><h3>Site Settings</h3><p>Use the tabs along the top: <b>Identity</b>, <b>SEO</b>, <b>Visitor access</b>, <b>Admin experience</b>, <b>Security</b>, <b>Logging &amp; alerts</b>, <b>Mail</b>, and <b>Optional modules</b>. <b>SEO</b> sets the site URL used for canonical links and the sitemap, the home and page title format, the description and share image used by search results and link previews, Google and Bing verification codes, structured data, extra <code>robots.txt</code> rules, and whether search engines may index the site at all; see the <a href="docs/seo.md" target="_blank" rel="noopener noreferrer">SEO guide</a>. In <b>Identity</b>, the <b>Background image</b> field sits beside the header image (logo). Upload one PNG, JPEG, GIF, WebP or AVIF image through <b>Files</b>, then enter its site-relative path, such as <code>files/background.jpg</code>. Every theme with an image backdrop uses that same image after reload; themes without one keep their design. Leave the field blank to restore bundled backgrounds. Switching tabs keeps your edits; <b>Save Settings</b> saves all tabs together. Use the left and right arrow keys to move between tabs. Controls site identity, visitor access, privacy details, operational alerts, contextual tips, themes, and optional modules. Most presentation changes appear after reload.</p></article>
          </div>
        </div>
      </section>

      <section id="docs-accounts" class="ghotiGuideSection">
        <span class="ghotiGuideNumber">06</span>
        <div>
          <h2>Users &amp; access</h2>
          <p>Users may view private pages, post on boards, and change their own password. Administrators additionally receive the Workspace management tools. In <b>Users</b>, edit account details, grant or revoke admin access, and remove accounts. When boards are enabled, each account also shows its total post count and the boards it moderates: press <b>Moderates</b> to choose them. A moderator can edit or remove any post on their board and lock, pin or delete its topics; administrators moderate every board. The application protects the last administrator from accidental demotion or deletion.</p>
          <h3>Confirming a new registration</h3>
          <p>When public registration is on and outbound mail has been tested, the registrant must enter the six-digit email code before Ghoti creates the account. The code lasts fifteen minutes and allows five attempts. Without a working mail setup, Ghoti creates the account after the registration form is submitted.</p>
          <p>To review new accounts before they can sign in, enable <b>Admin verifies new accounts</b> beside <b>Allow new user registration</b> in <b>Site Settings &rarr; Visitor access</b>. In <b>Admin Menu &rarr; Users</b>, open <b>Pending approvals</b> and select <b>Approve</b> or <b>Decline</b>. Approval allows the user to sign in, and declining removes the registration. Turning off the setting applies to future registrations. Accounts already awaiting approval still need a decision.</p>
          <h3>Two-factor sign-in</h3>
          <p>When <b>Require an emailed sign-in code for administrators</b> is on (Site Settings &rarr; Security), an administrator signs in with their password and then a six-digit code sent to the address on their account. The code is also the first thing in the e-mail&rsquo;s subject line, so it can be read from a phone notification. It lasts ten minutes, can be used once, and an incorrect one counts towards the same throttle as an incorrect password.</p>
          <p><b>Authenticator app instead of e-mail.</b> Any account can switch to an authenticator app (Google Authenticator, Microsoft Authenticator, Authy, 1Password and the like) under <b>Your account &rarr; Sign-in security</b>: scan the QR code, then confirm with the code the app shows and your password. From then on that account is asked for the app&rsquo;s code and sent no e-mail, so it keeps working when mail is down. A code works once; the same code cannot sign in twice. <b>Switch to e-mailed codes</b> returns the account to e-mailed codes (also needs the password, and is refused while mail is untested). If a phone is lost, another administrator presses <b>Reset app</b> on that account in <b>Users</b>. The QR code is drawn in the browser; the secret is never sent to an outside service, but it is stored in the database like the SMTP password, so protect database backups.</p>
          <p>A second switch beneath it, <b>Require it for ordinary members too</b>, extends the same step to every account. Consider what that means before turning it on: it puts the mail server in front of <em>every</em> sign-in on the site, not just administrative ones, and any member whose account has no valid email address is refused sign-in until one is added. Check <b>Users</b> for blank addresses first. It cannot be switched on by itself &mdash; the feature has to be on as well.</p>
          <p>The switch cannot be turned on until a test message has actually reached an administrator &mdash; or every administrator has already set up an authenticator app, since then none of them needs mail &mdash; because the code is delivered by email and there is no fallback &mdash; an automatic bypass whenever mail failed would not be a second factor. For the same reason it fails closed: if mail stops working, accounts on e-mailed codes cannot sign in (accounts using an app can). Recover by setting <code>"enableTwoFactor": false</code> in <code>ghoti.settings.json</code> on the server. An administrator with no valid email address is refused sign-in while this is on, so give every administrator an address first.</p>
          <p>Password recovery depends on enabled, working mail settings and <code>GHOTI_PUBLIC_URL</code>. Reset links are single-use and time-limited. A password change or account deletion invalidates existing sessions. Normal sessions expire after 30 minutes of inactivity and are bound to the browser and network address observed at login.</p>
          <div class="ghotiGuideCallout"><strong>Principle of least privilege:</strong> give admin access only to people who manage the site. Administrators can publish HTML, upload files, manage accounts, inspect analytics, and—when explicitly enabled—change web-server configuration.</div>
        </div>
      </section>

      <section id="docs-operations" class="ghotiGuideSection">
        <span class="ghotiGuideNumber">07</span>
        <div>
          <h2>Operations &amp; security</h2>
          <h3>Backups</h3>
          <p>Back up the database, <code>files/</code>, <code>ghoti.settings.json</code>, and the untracked database/mail configuration needed to rebuild the installation. Encrypt backups that contain credentials or user data, store a copy away from the web server, and test restoration periodically.</p>
          <p>Delivery depends on mail. Once mail is enabled and a test message has succeeded, each export is emailed as an attachment to every administrator and browser downloads are disabled, including direct requests to old download URLs; until then the exports are downloadable. The SQL dump contains password hashes and may contain SMTP credentials, so treat those messages and their mailboxes accordingly. See the <a href="docs/backups.md" target="_blank" rel="noopener noreferrer">backup delivery notes</a>.</p>
          <h3>Updates</h3>
          <p>Take a backup, deploy reviewed Git commits, preserve untracked per-site configuration, and let Ghoti run its guarded table provisioning. Module tables are brought up to date on the first request after a deployment — new tables created, new columns added, nothing dropped or retyped; see the <a href="docs/upgrading.md" target="_blank" rel="noopener noreferrer">upgrade notes</a>. Validate login, page publishing, uploads, mail, and any enabled optional module after deployment.</p>
          <h3>Monitoring</h3>
          <p>The Analytics screen includes recent application errors, the raw rotating log, and an analyzer for the web server’s own Apache access and error logs (read-only; it can also follow a log live). Enable critical alerts to notify every administrator account after repeated authentication/security events or application errors. Alerts require working mail (Site Settings &rarr; Mail). Each alert e-mail carries a number; <b>Analytics &rarr; Alerts</b> shows that alert&rsquo;s events and delivery. Debug logging is useful during diagnosis and should be disabled during normal operation.</p>
          <h3>Production checklist</h3>
          <ul class="ghotiGuideChecklist">
            <li>HTTPS is enforced and PHP does not display errors to visitors</li>
            <li>Database and SMTP credentials are untracked and minimally privileged</li>
            <li>Runtime JSON/log files and hidden paths cannot be downloaded over HTTP</li>
            <li>Public registration and optional modules are enabled only when needed</li>
            <li>Mail recovery, backups, and restore procedures have been tested</li>
            <li>Server, PHP, database, and image-processing packages receive security updates</li>
          </ul>
        </div>
      </section>

      <section id="docs-troubleshooting" class="ghotiGuideSection">
        <span class="ghotiGuideNumber">08</span>
        <div>
          <h2>Troubleshooting</h2>
          <dl class="ghotiGuideTroubleshooting">
            <dt>The site says the database is unavailable</dt>
            <dd>Check the connection settings in the PHP environment or <code>db.config.local.php</code> and confirm the required PHP extension is loaded. For MySQL or MongoDB, check the service, host, port, database name and account permissions. MongoDB requires a replica set. For SQLite, check the file path and directory permissions.</dd>
            <dt>Settings save fails</dt>
            <dd>Ensure the PHP service account can write <code>ghoti.settings.json</code> and the application directory is not read-only. Check the application log for the exact server-side failure.</dd>
            <dt>Images will not upload or convert</dt>
            <dd>Check PHP upload size limits, <code>files/gallery/</code> ownership and free space. HEIC, TIFF, and BMP conversion also needs ImageMagick available to the PHP service account.</dd>
            <dt>Password-reset mail does not arrive</dt>
            <dd>Save the Mail tab of Site Settings, send a test message, verify the From address and TLS name, then confirm <code>GHOTI_PUBLIC_URL</code>. Review SMTP and application logs without exposing credentials.</dd>
            <dt>HTML disappears from a page</dt>
            <dd>Use HTML mode and Preview to see the stored-safe result. Ghoti keeps common content markup but removes scripts, inline styles, forms, frames, event handlers, and unsafe URL schemes.</dd>
            <dt>A button is spinning and will not respond</dt>
            <dd>A button that starts work on the server shows a spinner and ignores further presses until that request finishes, so a slow save cannot be submitted twice. If it spins for a long time the server is slow or unreachable; wait, then reload and check Analytics &rarr; Log.</dd>
            <dt>An administrator lost the phone with their authenticator app</dt>
            <dd>Another administrator presses <b>Reset app</b> on that account in <b>Users</b>; it then gets e-mailed codes. If no administrator can sign in, set <code>"enableTwoFactor": false</code> in <code>ghoti.settings.json</code> on the server.</dd>
            <dt>robots.txt or sitemap.xml returns 404</dt>
            <dd>Set the Site URL under <b>Site Settings &rarr; SEO</b> and leave indexing on. The root addresses need <code>mod_rewrite</code> and <code>AllowOverride</code>; without them use <code>seo.php?file=robots</code> and <code>seo.php?file=sitemap</code>.</dd>
            <dt>An admin tool is missing</dt>
            <dd>Confirm the account still has admin access. Apache Vhosts additionally must be enabled under Site Settings and the page reloaded.</dd>
          </dl>
          <p class="ghotiGuideFinish">Still investigating? Reproduce the problem once, note the time and action, then compare it with the newest entries in Analytics → Log. Avoid enabling debug logging longer than needed.</p>
        </div>
      </section>
    </div>
  </div>
</section>
HTML;
}

ghoti_async_register('printDocumentation');
?>
