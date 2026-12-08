=== Trippost ===
Contributors: trippost
Tags: travel, map, route, travel blog, location
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.11.11
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Turn your travel blog into a live route: a location per post, your trips on a map, and notifications for followers.

== Description ==

Trippost turns your travel blog into a live route, while every photo, story and location stays on your own site.

* **A location for every post.** Use the Trippost panel in the editor, or a custom field `TP-location` with a place name or coordinates.
* **Route map and Route globe blocks.** Your journey on a map, or drawn on a spinning globe with flags and a distance counter.
* **Trips.** Categories that start with a year ("2024 Africa") become trips on the map automatically.
* **Import from Polarsteps.** Bring a Polarsteps trip to your own site as draft posts, with text, photos, dates and locations. One post per step, per day or per week.
* **Followers.** Readers follow your blog in the Trippost app for iPhone and, if you switch it on, get a notification for every new step.

= Free =

Trippost is free to use, with no ads and no account. It started on the overland travel blog [pamoja.earth](https://www.pamoja.earth). Website, help and support: [trippost.app](https://trippost.app/).

= Credits =

* Country borders: Natural Earth (public domain), simplified.
* Flags: flag-icons by Panayiotis Lipiridis (MIT).
* D3 (d3-geo, d3-array) by Mike Bostock (ISC) and topojson-client (ISC).
* Leaflet (BSD-2-Clause).
* QR Code Generator for JavaScript by Kazuhiko Arase (MIT).

== External services ==

Trippost needs no account or API key, but it connects to the services below. Your posts, photos and locations stay in your own database.

= OpenStreetMap Nominatim (place search, off by default) =

What and why: finds the coordinates of a place name, or the name of a place on the map, so a post can get a location.
What is sent and when: only when you switch on "Place lookup" under Trippost → Settings (off by default). This one setting controls all contact with nominatim.openstreetmap.org. When it is off, nothing is sent: in the editor you place a post by clicking on the map or with coordinates, and type the place name yourself. When it is on: in the Trippost panel in the post editor, when you search for a place your browser sends the search text, and when you click on the map or drag the pin it sends those coordinates, to fill in the place name and country. And when a TP-location custom field holds a place name, your site sends that name once from the server to the same service, and for coordinates it sends them to find the place name and country (results are cached), with your site's address in the User-Agent header as the Nominatim usage policy asks. Nothing else is sent.
Provided by the OpenStreetMap Foundation. Usage policy: https://operations.osmfoundation.org/policies/nominatim/ — Privacy policy: https://osmfoundation.org/wiki/Privacy_Policy

= Map tiles (map styles "Map", "Satellite" and "Terrain", off by default) =

By default every map, also the one in the post editor, uses the "Simple" style: land, borders and your route, drawn from a world map inside the plugin (Natural Earth, public domain). It loads nothing from other sites. The three styles below are only offered when you switch on "Online map tiles" under Trippost → Settings. Then the browser of everyone who views a map loads map images from the tile server of the chosen style. Mention this in your privacy policy.

= OpenStreetMap map tiles (map style "Map") =

What and why: the map images for the Route map block, the mini map and the map in the editor.
What is sent and when: only with Online map tiles on, every time a map with this style is shown, the visitor's browser loads tiles from tile.openstreetmap.org. The tile server receives the visitor's IP address and the area of the map being viewed.
Provided by the OpenStreetMap Foundation. Tile usage policy: https://operations.osmfoundation.org/policies/tiles/ — Privacy policy: https://osmfoundation.org/wiki/Privacy_Policy

= Esri World Imagery and World Boundaries and Places (map style "Satellite") =

What and why: satellite images, with a layer of borders and place names on top, when you choose the "Satellite" style.
What is sent and when: only with Online map tiles on, every time a map with this style is shown, the visitor's browser loads tiles from server.arcgisonline.com (services World_Imagery and Reference/World_Boundaries_and_Places). The tile server receives the visitor's IP address and the area of the map being viewed.
Provided by Esri. Terms of use: https://www.esri.com/en-us/legal/terms/full-master-agreement — Privacy policy: https://www.esri.com/en-us/privacy/overview

= OpenTopoMap (map style "Terrain") =

What and why: topographic map images when you choose the "Terrain" style.
What is sent and when: only with Online map tiles on, every time a map with this style is shown, the visitor's browser loads tiles from a.tile.opentopomap.org, b.tile.opentopomap.org and c.tile.opentopomap.org. The tile server receives the visitor's IP address and the area of the map being viewed.
Provided by OpenTopoMap. Terms and privacy: https://opentopomap.org/about

= Trippost relay (follower notifications, off by default) =

What and why: sends a push notification to people who follow your site in the Trippost app, and to you when someone asks to follow.
What is sent and when: only when you switch on "Notify followers" under Trippost → Settings (and, for your own follow requests, "Follow requests on my iPhone"; see below). The first time a post with a location is published, your site sends its own address and the post ID to the relay at https://www.pamoja.earth/trippost-relay/. The relay then reads that post from your site's public REST API and notifies your followers. For a post for followers only, the site also sends anonymous numbers for the followers who use the app (no names or email addresses), and the relay notifies only them, with just the title. You can switch this off per post.
When you approve a follow request, the site sends the anonymous number of that follower, so the relay can tell their phone. Follow requests on your own iPhone are a separate setting, "Follow requests on my iPhone" under Trippost → Settings, also off by default. Only when it is on, you have linked your iPhone (Trippost → Followers) and someone asks to follow, the site sends the name that person gave and an anonymous number for your phones; the relay shows that name in the notification on your phone. The name is not stored: the relay passes it on to Apple Push Notification service and keeps only the time of each request, for one hour, to limit the number of notifications. Nothing else is sent.
Provided by Trippost. Terms and privacy policy: https://trippost.app/privacy/

= Polarsteps (only when you import a trip) =

What and why: imports a public Polarsteps trip as draft posts. This is a service the site owner chooses to use: no Polarsteps account, login or API key is needed, only a link to a trip that is public at the time of the import.
What is sent and when: only when you use Tools → Import → Polarsteps with a trip link. Your site asks the Polarsteps API (api.polarsteps.com) for that trip by its trip id, and downloads the photos (and videos, if you choose) of the posts you import from polarsteps.s3.amazonaws.com, media.prod.polarsteps.com and s3.wasabisys.com (videos). The downloaded files are stored in your own media library; your published posts never load anything from Polarsteps. For safety, the plugin only downloads from these Polarsteps hosts. The small previews in the import list are downloaded by your site as well and kept only until the import is cleaned up: your browser loads nothing from Polarsteps. Nothing about your site is sent. Importing from a data export (zip) uses no outside service. Trippost is not made by or affiliated with Polarsteps.
Provided by Polarsteps. Terms: https://www.polarsteps.com/legal/terms — Privacy policy: https://www.polarsteps.com/legal/privacy

== Installation ==

1. Install and activate the plugin.
2. Give your posts a location: the **Location** panel in the post sidebar, or a custom field `TP-location`. Trippost → How to use in the admin menu shows how.
3. Add the **Route map** or **Route globe** block to a page.

== Frequently Asked Questions ==

= What can I put in TP-location? =

A place name (`Arusha, Tanzania`), coordinates (`-3.3865, 36.6822`, with N/S/E/W, or in degrees, minutes and seconds), or a map link with coordinates in it. Add `| name` to choose the name shown on the map. The post moves as soon as you save it. A place name needs "Place lookup" switched on under Trippost → Settings (off by default, it uses OpenStreetMap Nominatim); coordinates always work.

= How do I see the Custom Fields box? =

In the post editor: ⋮ (top right) → Preferences → General → Custom fields → Show & Reload Page.

= Can I add a location from the WordPress app? =

Yes. The WordPress app for iPhone/iPad and Android has no Custom Fields box, so type `TP-location: Arusha, Tanzania` (and optionally `TP-odometer: 245310`) on a line of its own in the post. When you save, Trippost takes the line out of the text and stores it in the custom field.

= What is TP-odometer? =

Optional. Add the reading of your odometer now and then (for example `245310`) and the globe counts the real kilometres driven, from your first reading to your last. Without readings the globe has no kilometre counter.

= How do I split my journey into trips? =

Give your posts a category that starts with a year, like "2024 Africa": Trippost turns it into a trip automatically. Or create trips by hand under Posts → Trips.

= Can I keep posts for followers only? =

Yes. Edit a trip under Trippost → Trips and set "Who can read the posts" to Followers only, or pick it per post in the Trippost panel. Visitors who are not a follower see the title, the featured photo and the month, with a form to ask to follow. They are left out of maps, feeds and the API. Approve requests under Users → Followers, or create an invite link there. Followers do not get an account or a password: they sign in with a link sent by email. Email addresses are stored only as a fingerprint once a request is handled.

= How do I import my Polarsteps trip? =

Go to Tools → Import → Polarsteps. Paste the link of your trip (the trip has to be public for a moment; you get a reminder to set it back), or upload your Polarsteps data export. You see a list of proposed posts with a preview photo: tick the ones you want, change titles, choose one post per step, per day or per 7 days (crossing a border always starts a new post), and import. Everything becomes a draft; followers get no notification for these old steps. "Undo this import" moves the drafts to the bin again.

= Do I need an account or API key? =

No.

= What happens to my data if I remove the plugin? =

Locations are stored as post meta and trips as a taxonomy in your own database. They stay there.

= Where is the app? =

The Trippost app for iPhone is on the App Store: https://apps.apple.com/app/id6829214322

= What can my linked iPhone do on my site? =

Only read your follower counts, upload photos and send new steps as draft posts. You link it under Trippost → Followers; WordPress makes an application password for the app. That password only works for the plugin's own app routes (/wp-json/trippost/v1/admin/): every other part of the REST API, and XML-RPC, refuses it, so the app cannot change plugins, themes, users or settings. You publish in WordPress. To unlink a phone, use Remove on the Followers screen or Users → Profile → Application Passwords.

== Screenshots ==

1. The Route globe block: your journey drawn on a spinning globe, with the flags of the countries you reach and the distance driven.
2. The Route map block with all your trips, each in its own colour. Switch between map, satellite and terrain.
3. The Trippost panel in the editor: click the map or drag the pin (or, with Place lookup on, search a place). The odometer reading is optional.
4. A mini map in a post: this step on the route of its trip.
5. Import from Polarsteps, from a trip link or from your data export. Every step becomes a draft post.
6. Trippost → How to use, with a short guide to get started.

== Changelog ==

= 0.11.11 =
* "Place lookup" (off by default) now controls all contact with OpenStreetMap Nominatim, also in the post editor. With it off, the Trippost panel has no place search and a click on the map sets only the coordinates; you type the place name yourself. Switch it on with one click in the panel.

= 0.11.10 =
* New setting "Follow requests on my iPhone" (off by default): only when it is on, a new follow request sends the requester's name to the Trippost relay for the notification on your linked iPhone. Switch it on with one click on the Followers screen. Before, this came with "Notify followers".
* Settings: "Notify followers" now explains everything it sends.

= 0.11.9 =
* The application password of a linked iPhone now only works for Trippost's own app routes (reading, photos, draft posts). The rest of the REST API and XML-RPC refuse it, also for administrators.

= 0.11.8 =
* New map style "Simple", now the default: land, borders and your route, drawn from the world map inside the plugin. Maps no longer load anything from other sites unless you choose to.
* New setting "Online map tiles" (off by default) for the Map (OpenStreetMap), Satellite (Esri) and Terrain (OpenTopoMap) styles, also in the post editor. Switch it on with one click under Trippost → How to use. Sites that used these styles: switch it on to keep them.

= 0.11.7 =
* Polarsteps import: the previews in the import list now come from your own site (downloaded once, removed with the import); your browser no longer loads them from Polarsteps.
* The Trippost app can no longer revoke its own application password. To unlink a phone, use Remove on the Followers screen or Users → Profile → Application Passwords. The app only reads and sends drafts.

= 0.11.6 =
* New setting "Place lookup" (off by default). Only when it is on does your site ask OpenStreetMap Nominatim for the coordinates of a place name in TP-location, or for the place name and country of coordinates. Searching in the Trippost panel in the editor was not affected (since 0.11.11 it is: see above).
* Place lookup is easy to switch on: a box under Trippost → How to use, and a message at the top of the post editor when TP-location holds a place name, each with a "Switch on Place lookup" button. From the editor, that post is placed on the map at once.
* Route maps: followers-only steps are shown to followers, editors and administrators; authors and contributors see them only when they follow the site.

= 0.11.5 =
* Route globe: the kilometre counter only counts the distance between your odometer readings. Steps before the first reading and after the last one no longer add straight-line kilometres, and a single trip shows only its own part of the distance. Without readings the counter is not shown.

= 0.11.4 =
* Linking your iPhone now uses a WordPress application password. The app opens WordPress's own "Authorize application" screen; WordPress makes the password and checks it on every request. You find it under Users → Profile → Application Passwords, and on the Followers screen with Remove. The plugin no longer has its own sign-in for the app. Phones linked before must be linked again.
* Followers: new setting "Anyone may ask to follow". Switch it off and only people with your invite link can follow.
* Followers: a follow request must say how the person knows you.
* Follow requests from the app must be signed with the key they register.
* Route map: the map data for one post no longer shows drafts, private or password-protected posts to visitors.
* WP-CLI: run the Polarsteps import with --user=<login>.

= 0.11.3 =
* Route globe: several trips now make one connected route. The stretch between two trips is drawn as a normal line and counts for the distance, instead of a dashed flight that was left out.
* Route globe: the journey starts sooner. The spin at the start is shorter and the zoom to the first step is quicker.

= 0.11.2 =
* Galleries in posts made by Trippost (Polarsteps import or the app) no longer crop photos: each photo stays whole, and the space around it is filled with a blurred copy of the same photo. Your post content is not changed.
* Readme: the iPhone app is on the App Store.

= 0.11.1 =
* Polarsteps import: portrait photos from a data export now stay upright on servers without the PHP exif extension.

= 0.11.0 =
* New step from the Trippost app: a linked iPhone can send text, photos, a location and a category. It becomes a draft post; you publish it in WordPress.

= 0.10.0 =
* Linking your iPhone now also links a key that stays on the phone. The Followers screen lists linked phones, with Remove. A phone not used for 180 days is removed.
* Groundwork for posting from the Trippost app.

= 0.9.11 =
* Polarsteps import: two tabs or requests can no longer run the same import at the same time.

= 0.9.10 =
* Polarsteps import: unpacking a data export now keeps only the trip data, photos and videos, and skips every other file in the zip.

= 0.9.9 =
* Polarsteps import: the screen now says how much mobile data each way uses. With a trip link, photos go straight from Polarsteps to your site; uploading a data export sends the whole zip from your device.

= 0.9.8 =
* Followers: invite links can be copied again from the Invite links tab as long as they are valid. Links made before 0.9.8 keep working but cannot be shown.

= 0.9.7 =
* Followers: after you scan the QR code, the screen confirms when your iPhone is linked.

= 0.9.6 =
* Followers: on a computer, "Link my iPhone" shows a QR code to scan with your iPhone; on the iPhone itself it opens the app. The one-time code is made only when you click.

= 0.9.5 =
* Followers: leaving in the Trippost app no longer removes a declined request, so the same phone cannot ask again straight away.

= 0.9.4 =
* Followers: declined requests now stay under a new Declined tab for six months. In that time the same person (same email address, or the same phone in the app) cannot ask again and you get no email about it. After six months the entry is removed and they may ask again. Undo puts a request back under Requests; Forget now removes it at once. Only the name and a fingerprint of the email address are kept.
* Trippost app: shows "Request declined" with the date from which the person may ask again.
* Trippost app: get a notification on your iPhone for each new follow request. Open Trippost → Followers on your iPhone and tap "Notify me in the Trippost app". Works for administrators only; the link is valid once, for ten minutes. Needs Trippost relay 0.4.0.

= 0.9.3 =
* Trippost app: a follower gets a notification on their phone when you approve their follow request. Needs Trippost relay 0.3.0.
* The app gets its notification id while the request is still waiting.

= 0.9.2 =
* Posts and Pages: new column Who can read. In Bulk edit you can set several posts at once to Everyone, Followers only or Like its trip.
* Polarsteps import: publishing imported drafts with Bulk edit keeps the date of each step. Before, WordPress gave them all today's date.
* Trippost app: a trip whose posts are all for followers is now listed for everyone, as Follow to read, instead of missing.
* Polarsteps trip link: any form works now, with or without https:// or www, with extra text around it, or just the trip number. A link to a profile instead of a trip gets a clear message.

= 0.9.1 =
* Fix: on some hosts a large Polarsteps trip (many steps, long texts or emoji) did not import. After reading the trip you were back at the start, and the trip stayed in the list as "Not imported yet". The import now keeps its data in a file in wp-content/uploads/trippost-import.
* If the trip cannot be saved at all, you now see a message instead of the start screen.
* New Trippost menu in the admin sidebar: How to use, Trips, Import from Polarsteps, Followers and Settings in one place. Old links to Settings → Trippost and Users → Followers still work. After activating, the plugin opens How to use.

= 0.9.0 =
* Followers in the Trippost app: ask to follow, follow with an invite link, or link the app with a code by email when you already follow on the website. No password: each phone signs its requests with its own key.
* Followers with the app see the posts for followers in the app and get a notification when one is published (with only the title).
* Others see these posts in the app as "Follow to read", without place or text.
* Followers screen: shows the devices of each follower.

= 0.8.4 =
* Polarsteps import: a post with a step from the last 7 days notifies followers when you publish it. Older steps still never do.

= 0.8.3 =
* The plugin's website is now https://trippost.app (help, support and privacy policy).
* The External services section in this readme lists every server the plugin connects to.
* All HTML the plugin prints is escaped right before output.
* The confirm step on the Followers screen no longer uses an inline onsubmit attribute.

= 0.8.2 =
* Fix: the Polarsteps import stopped ("No answer from the server") when "Who can read" was set.
* The import can no longer make the same post twice when a request stops halfway: it carries on with the post it made.
* Errors during an import are now shown on the screen, per post.
* Author names with an ampersand show correctly in the import.

= 0.8.1 =
* The sidebar panel is now called Trippost: odometer reading, location and who can read the post in one place.
* New: Odometer (km) field in the panel. One reading per post; the globe uses it.
* TP-location and TP-odometer are removed once their value is stored (setting "TP- fields", on by default). Unreadable values stay.
* New WP-CLI command: wp trippost tidy [--run] to tidy up existing TP- fields.

= 0.8.0 =
* New: Followers only. Per trip or per post: others see a teaser with title, photo and month, and can ask to follow.
* New: Users → Followers to approve requests, stop followers and create invite links.
* New: followers sign in with a one-time link by email; no accounts or passwords. Email addresses are stored as an HMAC.
* New: the Polarsteps import has a "Who can read" column per post.
* Followers-only posts stay off maps, the globe, feeds, notifications and the Trippost API, and their text and location are removed from the WordPress REST API.

= 0.7.1 =
* Polarsteps import: the screen talks to the server with plain form requests (some hosts block multipart requests).
* Security: password-protected posts no longer show up in the app, on the maps or on the globe, and do not trigger follower notifications. Before, the app could show their full text.

= 0.7.0 =
* Import from Polarsteps (Tools → Import → Polarsteps): from a public trip link or a data export. A list with preview photos to choose posts and photos, one post per step, per day or per 7 days (new post at every border), category and author. Imports in small steps, continues after an interruption, no notifications for old steps, and can be undone.
* WP-CLI: `wp trippost polarsteps <link|zip|folder>` (preview, `--run` to import) and `wp trippost polarsteps-undo <token>`.

= 0.6.4 =
* TP-location with only coordinates now gets a place name and country from OpenStreetMap, so the step has a name and a flag. A name after "|" still wins.

= 0.6.3 =
* Posting from the WordPress app: type `TP-location: …` or `TP-odometer: …` on a line of its own in the post. On save the line is taken out of the text and stored in the custom field.
* Settings → Trippost → How to use explains posting from the WordPress app for iPhone/iPad and Android.

= 0.6.2 =
* Route globe: brighter colours (blue ocean, sandy land, red route, yellow countries) and a starry sky.
* The flag and name of the country you are travelling in now show on the map, on that country.

= 0.6.1 =
* Trips follow their category when you rename, merge or delete it.

= 0.6.0 =
* TP-location custom field works on save: a place name, coordinates in most notations, or a map link.
* Categories that start with a year are used as trips automatically.
* Short "How to use" on the settings page, also linked from the plugins list.

= 0.5.1 =
* Route globe can be driven by the Trippost app: choose trip, period, speed and camera, and record a video frame by frame.

= 0.5.0 =
* New: Route globe block, with trip or date range, camera, format and speed. Countries are worked out from the location, no setup needed.
* Distances from odometer readings in the custom field TP-odometer.
* /wp-json/trippost/v1/globe and a bare globe page (?trippost_globe=1) for the app.

= 0.4.0 =
* Follower notifications are now off by default: switch them on with "Notify followers" in Settings → Trippost.
* The "do not notify" option in the editor only shows when notifications are on.
* Readme: every external service listed with its terms and privacy policy.

= 0.3.1 =
* Import: the default custom field is now TP-location, and field names keep their capitals.

= 0.3.0 =
* Follower notifications through the Trippost relay, on by default. Only the site address and post ID are sent.

= 0.2.0 =
* Renamed from Waypost to Trippost. Existing Waypost data is moved over automatically on activation and the old plugin is deactivated.

= 0.1.1 =
* First version: location panel, trips, Route map block, REST API, import.
