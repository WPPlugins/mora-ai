=== Mora AI – Connect AI Agents to Your Site with Claude, ChatGPT & MCP ===
Contributors: morawp
Tags: ai, mcp, chatgpt, claude, content
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.37
License: GPLv3
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Connect Claude, ChatGPT or any MCP app to WordPress. You choose what it can do and approve what matters.

== Description ==

Mora AI connects your WordPress site to Claude, ChatGPT or any other AI app that supports MCP. Ask for what you want in plain words, and your AI does the work in WordPress: it drafts posts, updates pages, answers comments and fixes menus.

= Try asking =

* "Write a post about our spring sale and save it as a draft."
* "Reply to the new comments on my latest post."
* "Add alt text to the images in the Media Library that have none."
* "Add the Contact page to the main menu."
* "Write an SEO title and description for each of our service pages."

= You stay in charge =

From your MoraWP Workspace you choose what each AI app can do, on every website or just one. Set an action to Ask, and it waits for your approval. Activity shows what each app did and on which website.

Through Mora AI, your AI cannot install plugins or themes, manage users, add code, or change WordPress settings other than the site title and tagline. Posts, pages and comments go to the trash instead of being deleted, and media is never deleted.

= What your AI can work on =

* **Posts, pages and custom post types:** search, read, edit, schedule, publish, trash and restore, with revisions. New drafts can be posts or pages.
* **Categories and tags:** create and edit terms.
* **Media Library:** read details, edit titles and alt text, and upload still images.
* **Comments:** read, reply, edit and moderate individual comments.
* **Menus:** read menus, add items to classic menus, and add, edit, reorder or remove links in block navigation.
* **WooCommerce:** create and edit products and variations, and read orders and sales reports.
* **SEO:** read and edit the Yoast SEO, Rank Math and SEOPress title, description, focus keyword, indexing and social fields of a post, and read All in One SEO fields.
* **Translations:** WPML and Polylang languages and translation links.
* **Forms:** Contact Form 7, WPForms, Gravity Forms, Fluent Forms, Formidable Forms and Ninja Forms forms and entries.
* **Page builders:** read the structure and text of Elementor, Divi, Bricks, Breakdance, Beaver Builder, Avada and WPBakery pages.
* **Cache:** purge LiteSpeed Cache, WP Rocket or W3 Total Cache.
* **Site:** read site details and health, and change the site title and tagline.

Each integration appears only when its plugin is active on your site.

= How it works =

1. Install Mora AI and choose Connect to MoraWP. A WordPress administrator approves the connection on this site.
2. Add MoraWP to Claude, ChatGPT or your MCP app at `https://mcp.morawp.com/mcp`, and sign in.
3. Choose which websites and actions your AI can use.

Your AI then works with the WordPress permissions of the administrator who approved the connection. MoraWP signs every request with an Ed25519 key unique to the connection, and the plugin checks the signature, site, route, timestamp, nonce and body before it runs anything. No password is shared and no WordPress login is created.

Uploaded images are decoded and saved again with GD before they reach the Media Library. Publishing, scheduling, approving or restoring content requires its stored text to pass editorial validation. Cache purges work on single-site installs only.

Mora AI is made by MoraWP. It is not affiliated with or endorsed by the WordPress Foundation, Anthropic (Claude) or OpenAI (ChatGPT).

== Installation ==

1. Install and activate Mora AI.
2. Open Mora AI in wp-admin and choose Connect to MoraWP. Approve the connection, then select Confirm connection if WordPress asks. If you opened a setup link, press Continue to review it first.
3. In your MoraWP Workspace, choose which agents can reach the site.

Mora AI requires HTTPS and a MoraWP account, which you can create when you connect. On multisite, connect each website separately.

== Frequently Asked Questions ==

= Which AI apps can I use? =

Claude, ChatGPT, Cursor and any other app that supports MCP (Model Context Protocol). The app connects to MoraWP, and you choose which of your websites it can reach.

= Do I need a MoraWP account? =

Yes. Mora AI connects your site to a MoraWP Workspace, where you manage agents, permissions and activity. You can create an account when you connect.

= Can an agent do something I did not allow? =

No. An agent can only use the actions you turned on for its Workspace and website, and WordPress permissions apply to every record it touches. Actions set to Ask wait for your approval.

= What happens when I deactivate, disconnect, or delete the plugin? =

Deactivating pauses access and keeps the keys for when you reactivate. Disconnecting, from the Mora AI screen, clears the signing key and connection state. Deleting the last installed copy removes its stored connection state. Each of these sends a signed notice to MoraWP when it can be reached.

= What happens if I move my website? =

If your WordPress Site URL changes, the Workspace owner chooses Moved in the MoraWP Dashboard to keep the existing connection at the new address. Supported REST routing changes at the same Site URL are picked up automatically. Choose New website for a separate copy.

== Screenshots ==

1. Connect your website to MoraWP from the Mora AI screen in WordPress.
2. Once connected, Mora AI shows the Workspace and when MoraWP last heard from your site.

== External services ==

Mora AI connects to MoraWP, a hosted connection and MCP service, through the MoraWP Gateway at api.morawp.com (a locally configured Gateway origin can replace it). It sends nothing until a WordPress administrator starts a connection, continues a setup link or runs diagnostics, and then sends only the data below, at the moments below. MoraWP's [Terms of Service](https://morawp.com/terms) and [Privacy Policy](https://morawp.com/privacy) apply.

* **Setup links.** Opening a setup link shows a local confirmation first. Pressing Continue sends the setup token, WordPress URL and home URL to the Gateway's preview endpoint; while the link is pending, reopening it or the Mora AI screen sends them again to refresh the preview. Declining a reviewed link sends its token.
* **Connecting.** Starting approval sends the site and callback URLs, the REST prefix, an installation ID, a callback secret, the connection mode, the WordPress and plugin versions and the site capabilities, plus the setup token and home URL when it starts from a setup link. Completing approval sends the connection code and token, the approving administrator's WordPress user ID, the policy acknowledgment and the site details above again; approving a setup link also sends that administrator's WordPress username. Staging the connection sends one signing public key, two key IDs and the site capabilities. When an administrator clicks Confirm connection, WordPress sends the connection request ID, the staged credential ID and the connection token, and sends the same request once more right away if the first reply is lost or unreadable, or the Gateway returns a temporary error. Private keys never leave the site or service that generated them.
* **Site capabilities.** The WordPress version, whether the REST API is available, whether the site is multisite, whether the signed-in administrator can upload files, the Mora AI edition and catalogue profile, the plugin version and the number of available actions.
* **Pending requests.** An open approval polls with its request ID and proof. Cancelling a pending connection sends its request ID, callback secret and request revision. If the Gateway does not confirm the cancellation, WordPress resends the same fields through WP-Cron or the next load of the Mora AI screen, for up to 24 hours.
* **Status.** A connected site sends its installation and connection identifiers, WordPress and home URLs, canonical HTTPS REST base and prefix, versions, site capabilities and catalogue fingerprint, and its connection health (connection state, error code and time). It sends this when an administrator opens the Mora AI screen or clicks Check now, right after a connection is confirmed or restored, through WP-Cron twice a day, when the plugin is reactivated, and after the WordPress or home address changes. While a copied-site proposal waits for an administrator to click Reconnect, these reports also carry the proposal's ID.
* **Identity checks.** When the Gateway checks a pending connection's identity or proposes treating a copied site as a new website, WordPress answers with a signed reply carrying its installation ID and site URL and, for a proposal, whether it waits for an administrator to click Reconnect.
* **Deactivate, disconnect and delete.** Each sends an event signed with the connection's lifecycle key, carrying the connection request ID, site ID, site URL and installation ID.
* **Diagnostics.** When an administrator runs diagnostics, the plugin requests the Gateway's health and network endpoints, which see the request's source IP, and the site's own REST API. These requests carry no site data.
* **Browser links.** Approval opens in the browser on the Gateway or a morawp.com host. Dashboard (app.morawp.com), documentation (docs.morawp.com) and support (morawp.com) links open only when clicked. Your AI app connects to `https://mcp.morawp.com/mcp` through its own client, not through this plugin.
* **WordPress Core languages.** When you request a language pack or preview its availability, WordPress can send the WordPress version and current locale to api.wordpress.org. Installing a missing language downloads the requested Core pack from downloads.wordpress.org. This leaves the site language unchanged. [WordPress.org privacy policy](https://wordpress.org/about/privacy/) and [license](https://wordpress.org/about/license/).
* **Actions your AI runs.** For each approved, signed request, the plugin reads or saves local WordPress data and returns the action's fields to the Gateway. Integrations use each plugin's own local data and saves, and make no requests to vendor services. The fields can include the items below.
* **Posts, pages and custom post types.** Private, draft and password-protected content the approving administrator can read, and stored revisions of entries they can edit.
* **SEO and translations.** The requested SEO fields and saved post score, languages and post translation IDs. Yoast may queue its own indexable refresh after a post edit.
* **WooCommerce.** Product, variation and taxonomy fields, order summaries and details, and sales totals. Orders can include customer IDs, billing names and email addresses; order details can include billing and shipping addresses, phone numbers and purchased items. If you enabled WooCommerce webhooks, WooCommerce may send its own event payload to the destinations you configured.
* **Forms.** Form titles, field definitions, entry dates and inbox status, and submitted answers. A flag change or trash request returns the affected IDs and status.
* **Page builders.** The builder version, and a page's structure and literal heading and text fields.

== Source code ==

The ZIP includes the unminified admin JavaScript and CSS in `build/`, the editable first-party TypeScript and stylesheet entry point in `src/`, and the PHP sources used by the plugin.

WordPress Scripts bundles `src/admin.tsx` and extracts the WordPress script handles and build hash into `build/admin.asset.php`. The packaging step adds the WordPress direct-access guard to that manifest. Tailwind compiles `src/admin.css` and the classes used in the admin source into `build/admin.css`. To produce `src/generated/ui-tokens.css`, the build copies the UI theme's inline Tailwind tokens and applies its light overrides to the default CSS variables, scoped to the Mora AI admin screen.

Mora AI's own code is licensed under the GNU GPL version 2 or later. Because the admin bundle includes Apache-2.0 components, the plugin as distributed uses the GPL version 3 option, which is the license named in the header above. The bundled package versions, source references and license texts are in `third-party-licenses.txt`.

== Changelog ==

= 1.0.37 =
* Preview and install a WordPress language pack without changing the current site language.

= 1.0.36 =
* General improvements.

= 1.0.35 =
* Introduce the small editorial catalogue and a local confirmation for setup links.

== Upgrade Notice ==

= 1.0.37 =
Install WordPress language packs directly through your Agent.

= 1.0.36 =
General improvements.

= 1.0.35 =
Review the editorial catalogue in your MoraWP Workspace.
