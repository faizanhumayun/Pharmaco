# Running Pharmaco on the shop's own computer

For a shop whose internet is unreliable. The shop's computer runs the whole
application and holds the real books, so the counter keeps working with no
internet at all. Whenever it is online it sends a copy to the platform, where
the owner can read it — and only read it — from anywhere.

```
 SHOP (Windows PC or Mac)                  PLATFORM (the hosted site)
 ┌───────────────────────────┐   every 5 min, when online   ┌──────────────────────────────┐
 │ Pharmaco + MySQL          │ ───────── snapshot ────────▶ │ the shop's own database      │
 │ the real books            │                              │ read-only copy               │
 │ counter, stock, closing   │                              │ yourdomain.com (sign in)     │
 └───────────────────────────┘                              └──────────────────────────────┘
        other shop PCs open it                                     the owner opens it
        over the shop's network                                    from home or a phone
```

Nothing is ever entered into the online copy. It is replaced whole by each
snapshot.

## Part 1 — on the platform (once per shop)

1. **Register the shop.** Back office → **Shop copies** → Register a shop. A
   name is all it needs.
2. **Copy the two lines it shows** — `MIRROR_PUSH_URL` and `MIRROR_PUSH_TOKEN`.
   "Show token" shows the same token again at any time (for a replacement
   computer); "New token" makes another and stops the old one working.

There is nothing to create on the server: no database, no subdomain. The
shop's copy is kept in the platform's own database, beside the businesses that
work online, and is marked read-only.

**How the owner sees it:** they sign in at the platform's ordinary sign-in
page with the same email and password as in the shop. The shop's businesses
are simply there, with a bar across the top saying they are a read-only copy
and how old. In the back office they are listed with "Runs in the shop".

Things that follow from sharing one database:

- **Record numbers look different online.** Each shop is given a block of
  numbers, so the shop's transaction 1292 is 100,001,292 in the first shop's
  copy. Bill numbers printed on receipts are not affected.
- **The platform's own new records get large numbers too** once the first copy
  arrives (100,000,000,000 and up), so they can never collide with a shop's.
  Existing records keep their numbers.
- **Logins are matched by email.** A shop's login that does not exist on the
  platform is created with the shop's name and password, never as a platform
  administrator. A login the platform already has is left exactly as it is.
- **If the business's address is taken** on the platform, the copy's gets the
  shop's short name added to it.
- Up to 999 shops fit this way.

A shop can still be given a database of its own instead (tick the box when
registering): for a very large shop, or to keep one entirely apart. That one
is opened at `https://yourdomain.com/copy/<short-name>` and has its own
sign-in. Its database has to exist, or the site's database user has to be
allowed to create it.

## Part 2 — on the shop's computer (once)

Use one computer that stays switched on during opening hours.

### Getting the installer

There is no separate download: the installer is built from this project, on a
developer's machine, whenever a shop needs one or an update is ready.

```
shop/package.sh windows     ->  dist/pharmaco-shop-windows.zip   (about 145 MB)
shop/package.sh mac         ->  dist/pharmaco-shop-mac.zip       (about 16 MB)
```

Copy the zip to the shop's computer (USB drive, or a download link).

### Windows

The kit carries PHP, the MariaDB database and the application, so it installs
with no internet and nothing else to set up first.

1. Unzip `pharmaco-shop-windows.zip` anywhere (the Desktop is fine).
2. Open the folder and double-click **Install Pharmaco**. Say Yes when Windows
   asks for administrator rights.
3. Answer its two questions: the values from Part 1 (leave both empty to set
   up the online copy later). It does not ask for a login: the first (back
   office) login is built in, and is not shown on the screen.
4. It finishes by opening `http://pharmaco:8080` and printing the address
   other computers in the shop should use. `pharmaco` is a name the installer
   gives this computer in Windows' hosts file, so it works on this computer
   only; `http://localhost:8080` opens it too.

What it does: puts everything in `C:\Pharmaco`, creates the database as a
Windows service (`PharmacoDB`), starts the application whenever the computer
is on, runs the once-a-minute scheduler that sends the online copy, opens
port 8080 on the Windows firewall for the shop's own network, and puts
**Pharmaco** and **Pharmaco Till** on the desktop and in the Start menu, with
Pharmaco's icon (`shop/windows/Pharmaco.ico`).

Both open Pharmaco in a window of its own: Edge or Chrome in app mode
(`--app`), with no address bar or tabs and Pharmaco's icon on the taskbar. It
is the same Laravel application underneath; each keeps a browser profile of
its own (`C:\Pharmaco\app-browser`, `C:\Pharmaco\till-browser`). Other
computers in the shop get the same window by installing the site as an app
from the browser's menu (Apps → Install Pharmaco), which
`public/manifest.webmanifest` makes possible.

**Pharmaco Till** also starts the browser with `--kiosk-printing`, so pressing
Print sends the slip straight to Windows' default printer with no preview —
make the slip printer the default. It keeps a browser profile of its own
(`C:\Pharmaco\till-browser`), so the first time it is opened it asks for the
sign-in once. A web page cannot skip the preview by itself; only a browser
started this way does.

### Mac

The Mac kit carries the application; PHP and MySQL come from Homebrew.

1. If Homebrew is not installed, install it from brew.sh first.
2. Unzip `pharmaco-shop-mac.zip` and double-click **Install Pharmaco**. If
   macOS refuses because it was downloaded, right-click it and choose Open.
3. Answer the same questions as on Windows.

It puts the application in `~/Pharmaco`, creates the `pharmaco` database,
starts it with the Mac, and adds a **Pharmaco** icon to the Applications
folder (drag it to the Dock). The icon opens Pharmaco in the browser and
starts it first if it is not running.

On a Mac that already runs MAMP, the installer uses MAMP's MySQL instead of
installing another. MAMP must be started for Pharmaco to work.

### After installing (either system)

1. Sign in at `http://pharmaco:8080/back-office/login` (Windows) or
   `http://localhost:8080/back-office/login` (Mac) with the built-in
   back office login. Change its password straight away (Profile): every
   installation starts with the same one.
2. Create the business, bring in its data and finalise the opening balance as
   usual.
3. **Importing an old POS file on Windows needs one extra step**, because a
   Windows computer cannot read `.mdb` files itself. Convert the file first on
   a computer that can (a Mac or Linux machine with this project and mdbtools):

   ```
   php artisan oldpos:convert "posdbase.mdb"
   ```

   It writes `posdbase.pharmaco.json` beside it. Copy that file to the shop's
   computer and upload it on the import page exactly as the `.mdb` would have
   been. It holds only the product, supplier and customer lists.

### Other computers in the shop

They open the address the installer printed, for example
`http://192.168.1.20:8080` — over the shop's own network, no internet needed.
Give the main computer a fixed IP address on the router so that address does
not change.

For the same icon and window as the main computer, copy the kit to the other
computer and double-click **Add Pharmaco to this computer**
(`shop/windows/add-to-computer.ps1`). It asks for the main computer's
address, checks Pharmaco answers there, and puts Pharmaco and Pharmaco Till
shortcuts (browser in `--app` mode, Pharmaco's icon) on that person's desktop
and Start menu. Nothing is installed and no administrator rights are needed.
The browser's own "Install app" is not offered instead: Edge and Chrome allow
it only on https or `localhost`.

### Updating

Build a new kit, copy it to the shop's computer and run **Install Pharmaco**
again. It replaces the application and keeps the books, the settings and the
backups. Update the platform at the same time.

### Checking the online copy is being sent

The bar at the top of every screen says where things stand: "Online · synced",
"Online · sync pending" (with a **Sync now** button), or "Offline". Hovering
over it gives the reason when something is wrong.

To send one now and see exactly what happens, run these two commands.

**Windows** — Start → type `cmd` → right-click Command Prompt → Run as
administrator, then:

```
cd C:\Pharmaco\app
C:\Pharmaco\runtime\php\php.exe artisan mirror:push --force
```

**Mac** — in Terminal:

```
cd ~/Pharmaco/app
php artisan mirror:push --force
```

What it prints, and what to do:

| It says | Meaning |
|---|---|
| `Sent. The online copy is up to date.` | Working. The business shows on the platform, read-only. |
| `Not sent: MIRROR_PUSH_URL and MIRROR_PUSH_TOKEN are not set` | The two values from Part 1 are missing from the `.env` file (`C:\Pharmaco\app\.env`, or `~/Pharmaco/app/.env`). |
| `The platform could not be reached` + a reason | "Could not resolve host": the address is mistyped, or there is no internet. "SSL certificate": run a newer installer, which carries the certificates. |
| `The platform did not accept the snapshot` + a reason | "token is not recognised": the token is wrong; make a new one under Shop copies. Anything else: send the reason to whoever looks after the platform. |

`--force` sends even when nothing has changed; without it, unchanged books
are not sent twice.

### Removing it

**Uninstall Pharmaco** stops it starting with the computer. It deliberately
leaves the application folder and the database — the books — where they are.

## Part 3 — what each side sees

- **The shop** uses `http://pharmaco:8080` on a Windows shop computer,
  `http://localhost:8080` on a Mac (or the computer's IP address from others).
  Everything works without internet: the till, receiving stock, closing the
  day, reports.
- **The owner** signs in at the platform's ordinary sign-in page with the
  **same email and password as in the shop**. A bar across the top says it is
  a read-only copy and how old it is. Anything that would change the books is
  refused with a message.
- **The back office** → Shop copies shows when each shop's last snapshot
  arrived, and the reason if one failed.

## Pausing a shop to fix something

Sometimes the back office has to correct something in a shop's books. The
books can only ever be entered in one place, so the shop's computer is paused
while that happens.

1. In the back office open **Businesses** and switch the shop **off**.
2. Within a minute or two the shop's computer sends its last entries and
   locks. Every screen there shows "We are fixing an issue" with the support
   number (kept under **Shop copies**). The business now says
   **Back office · fixing**, and can be opened and changed like any other.
3. Fix what needs fixing.
4. Switch the shop back **on**. Only what you changed, added or removed goes
   back. The shop's computer applies it, checks that every table and the
   ledger add up to what was sent, and opens by itself.

Things to know:

- The shop's computer has to be online to hear about the switch, in both
  directions. Until its last entries arrive the copy stays read-only and the
  business says "Waiting for the shop to lock".
- If the changes cannot be sent back, or you change your mind, use **Give up
  the fix and reopen the shop**: the shop opens with its own books as they
  were, and what was changed online is replaced by them.
- Logins and payment methods changed during a fix do not go back; change
  those on the shop's computer.
- Both sides need this version. An older shop computer never locks, and the
  business stays on "Waiting for the shop to lock".

## Part 4 — backups, and moving the books

Every snapshot is also a full backup. The last 14 are kept on the shop's
computer in `storage\app\private\mirror\out` (change `MIRROR_KEEP_SNAPSHOTS`
to keep more). Copy that folder to a USB drive now and then.

- **Make a backup without sending it:** `php artisan mirror:push --local`
- **Put the books back** (a replacement computer, after running the installer on it):
  `php artisan mirror:restore C:\path\to\books-2026-11-22-092106.jsonl.gz`
  (on Windows, `php` is `C:\Pharmaco\runtime\php\php.exe`, run from `C:\Pharmaco\app`)
  It replaces everything in that computer's database, and asks first.
- **Move a business that started on the platform to a shop computer:** run
  `php artisan mirror:push --local` on the platform, download the file it
  writes, and restore it on the shop's computer as above. A snapshot is the
  whole installation, so do this only when the platform holds that one shop's
  data; from then on the shop's computer is the one that is used.

### When the shop's computer is lost, stolen or broken

The platform holds the books as of the last snapshot that reached it, so
nothing beyond that is lost even with no USB copy.

1. Back office → **Shop copies** → **Download books** beside the shop. The file
   (`books-<shop>-<date>.jsonl.gz`) is the shop's records turned back into the
   shop's own numbering: an ordinary snapshot.
2. Install Pharmaco on the new computer. For the address and token use
   **Show token**: the same token works, so nothing else has to change.
3. Restore the file on it:
   `php artisan mirror:restore C:\path\to\books-<shop>-<date>.jsonl.gz`
4. Sign in with the new computer's own back-office login. A restore always
   keeps this computer's back-office login (its password and the
   administrator flag); the platform's administrator password never travels
   in the file. The shop's people sign in as before.

Until step 3 is done the online copy is protected: a snapshot with no
businesses at all is refused when the copy has some, so a fresh installation
sending its empty books cannot replace it. The refusal shows on Shop copies.

If the shop was paused for a fix at the time, the file already holds the
fix: give up the fix in the back office once the new computer is restored,
and its books (which include the changes) become the copy again.

## Things to know

- **One place enters, the other reads.** Never enter data on both. The online
  copy cannot be edited for exactly this reason.
- **The copy is as old as the last snapshot.** If the shop has been offline
  since morning, the owner sees the morning. The bar at the top says so.
- **If the shop's computer fails**, the books are safe up to the last snapshot
  that reached the platform (Download books, above), and up to the last file
  on any USB copy.
- **The Windows kit's built-in web server answers one request at a time.**
  That is fine for a counter or two and the owner. A shop with many computers
  working at once should be moved to a full web server later.
