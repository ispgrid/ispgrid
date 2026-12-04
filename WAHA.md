# WhatsApp through WAHA

ISPGrid can send its customer messages (expiry reminders, recharge done, payment recorded, welcome) on WhatsApp
from an ordinary WhatsApp number you own, through [WAHA](https://waha.devlike.pro) (WhatsApp HTTP API). WAHA links
the number the way WhatsApp Web does, and the panel sends through it. It is available from ISPGrid v0.1.29.

WAHA is **optional and off by default**. It is not the official WhatsApp API. If you have more than about 300 active
customers, or cannot risk losing the number, use the official API through the wacrm provider instead.

## Read this first: the risks

- **WhatsApp may ban the number, for good.** Using WhatsApp through anything other than its own apps breaks
  WhatsApp's terms. 5 to 10 spam reports from customers can be enough for a ban. Nothing in ISPGrid or WAHA can
  undo one.
- **It is not meant for more than about 300 active customers.** A number that suddenly sends hundreds of messages a
  day looks like spam to WhatsApp, however careful the sending is.
- **Use a separate number for it**, never your personal number or the one customers call. Give it a profile photo
  and your business name, and start with customers who already chat with you, so the first messages land in
  existing chats.
- **The pacing lowers the risk; it does not remove it.** See [How the panel sends](#how-the-panel-sends).
- **WAHA is a third-party project** (by devlike.pro), not part of ISPGrid. ISPGrid pins the WAHA release it was
  tested with, but WhatsApp can change things that break WAHA until WAHA catches up. While it is broken, messages
  wait and then fail after a day.
- **The API key gives full control of the number.** Whoever has the WAHA address and key can send as you and read
  your chats. Keep WAHA reachable by the panel only (the install script does this) and keep the key private.

The panel shows the same warnings on its install page and will not send through WAHA until you tick
"I use it at my own risk" on the provider.

## What it needs

WAHA runs in Docker, either on the ISPGrid server itself or on a second server.

| | On the ISPGrid server | On another server |
|---|---|---|
| System | the ISPGrid server (Ubuntu or Debian) | Ubuntu or Debian with systemd, root access, IPv4 |
| Memory | about 500 MB for WAHA; the script stops below 1 GB total | same |
| Disk | a fixed 3 GB volume for WAHA; the script stops below 4 GB free under `/var/lib` | same |
| Docker | installed by the script (`docker.io`) if missing | same |
| Network | WAHA listens on `127.0.0.1:3000` only | port 3000 open to the panel's IP only (the script sets this); the server needs internet access to reach WhatsApp |
| Phone | a phone with WhatsApp (or WhatsApp Business) on the number, to link it once | same |

On the ISPGrid server, WAHA's memory and disk come out of what the panel, MariaDB and FreeRADIUS use. On a small
server (1 to 2 GB of memory), a second server is the safer choice.

What the install script sets up, either way:

- WAHA with the GOWS engine (no browser inside, so it stays light), image `devlikeapro/waha:gows-2026.11.1`.
- No media and no chat history downloaded; only one day of history synced when the number links.
- Its data (the linked number) on a 3 GB disk image mounted at `/var/lib/ispgrid-waha`, so it can never fill the
  server's disk. The panel warns when that volume is nearly full.
- No WAHA dashboard and no Swagger page.
- A random 40-character API key, kept in `/etc/ispgrid-waha.env` (readable by root only).
- On another server: a firewall rule that lets only the panel's IP reach port 3000. Docker skips ufw for the ports it
  publishes, so the rule lives in iptables (`DOCKER-USER`) and is re-applied on boot by the
  `ispgrid-waha-firewall` service. The port is published on IPv4 only, so IPv6 cannot get around the rule.

## Install

In the panel, open **Notifications, Providers**, find **WAHA** and click **Install WAHA on your own server**. The
page repeats the risks; tick **I understand and agree** to see the commands.

### On the ISPGrid server

Over SSH, run:

```
sudo ispgrid waha install
```

It installs Docker if needed, starts WAHA on `127.0.0.1:3000` and fills in the WAHA address and API key under
**Notifications, Providers, WAHA**. WAHA stays off until you tick the risk box there (next section).

### On another server

On the install page, type the panel's IP address as the WAHA server will see it (its public IP if they talk over
the internet). The page then shows the command to run on the other server as root, like this:

```
curl -fsSL https://raw.githubusercontent.com/ispgrid/ispgrid/v0.1.29/deploy/waha/install.sh | sudo bash -s -- --panel-ip PANEL_IP
```

Use the command from your panel: it points at the script from the ISPGrid version you run. At the end the script
prints the **WAHA address** and **API key**. Paste both into **Notifications, Providers, WAHA**.

The key travels unencrypted over plain HTTP. If the panel reaches WAHA over the internet rather than a private
network or tunnel, put HTTPS in front of WAHA (a reverse proxy with a certificate) and use the `https://` address in
the panel.

## Switch it on

1. **Notifications, Providers, WAHA:** check the WAHA address and API key. Leave **Session name** empty (it uses
   `default`) unless you run WAHA with your own sessions.
2. Tick **I understand WhatsApp may ban this number, and that WAHA is not meant for more than 300 active customers.
   I use it at my own risk.**
3. Switch on **Send messages with this provider** and save. The panel sets up the WhatsApp session in WAHA.

## Link the number

1. Click **Connection** on the WAHA card (or open **Notifications, WhatsApp connection**).
2. On the phone, open WhatsApp, then **Linked devices, Link a device**, and scan the QR code.
   Or click **Get a pairing code** and type the code on the phone instead.
3. The page shows **WORKING** once the number is linked.

If the QR code runs out before you scan it, or WhatsApp drops the link, the page says so: click
**Start the session** for a new QR code.

Keep the phone switched on and online now and then; WhatsApp unlinks devices whose phone has been offline for about
two weeks.

## Make the rules use it

In **Notifications, Rules**, create or edit a rule and choose **WAHA** as its provider. WAHA sends the message text
as you write it, with the values filled in; there is no template approval as with the official API.

- **Recharge done** rules can **Attach the invoice PDF**, and **Payment recorded** rules can **Attach the receipt
  PDF** (with invoicing switched on). The customer gets the PDF in the same chat.
- **Send test** (on a saved rule) sends the message to a number you type, with a sample PDF when the rule attaches
  one. It goes out at once, and the next real message then waits its usual gap.

## How the panel sends

- **One message at a time**, a random 30 to 120 seconds apart, from one queue worker (`ispgrid-whatsapp`). A
  recharge message can therefore take a few minutes to arrive when several are waiting.
- **At most 4 messages an hour to one customer.** Extra ones wait their turn.
- Before each message the panel **checks the number is on WhatsApp** (if not, the message fails with
  "Not on WhatsApp") and **shows typing** for a moment, like a person.
- **Expiry reminders** go out within the sending hours (**Send from** and **Send until** under **Notifications,
  Providers, Message settings**, 09:00 to 21:00 by default) and only on the day they were made; a reminder that
  misses the day fails instead of going out late and wrong. Recharge, payment and welcome messages go out at once.
- **While the number is disconnected, or WAHA cannot be reached,** messages wait and go out once it is back. A red bar
  shows on every page after two minutes down. A message still unsent a day after it was queued fails, and you can
  retry it from **Notifications, Message log**.
- **If WAHA stops answering in the middle of a send,** the panel does not send it again, because it may already
  have reached the customer. The Message log marks it failed and says to check the chat before you retry it.
- **When WhatsApp limits new chats** on the number, reminders wait until the limit lifts.
- With Telegram alerts set up (**Notifications, Operator alerts**), you are told when WhatsApp has been disconnected
  for two minutes, when it is back, and when WhatsApp limits the number.

The panel checks the session every minute. WAHA also tells the panel straight away through a webhook to the panel's
own address (`/waha/webhook`, signed with a key the panel makes). If WAHA cannot reach the panel's address, nothing
breaks: the minute check covers it.

The panel never restarts the session by itself or logs the number out. It only does that when you click
**Start the session**.

## Look after it

On the ISPGrid server:

```
sudo ispgrid waha status                 # the container, its disk and the WhatsApp session
sudo ispgrid waha install                # run again to move WAHA to the release this ISPGrid version pins
sudo ispgrid waha remove                 # remove WAHA; its data and the linked number stay
sudo ispgrid waha remove --delete-data   # remove WAHA and its data; the number is unlinked for good
```

On another server, re-run the same `curl ... | sudo bash -s -- --panel-ip PANEL_IP` command to update WAHA. Re-running
the script is safe: it keeps the API key and the linked number. To remove WAHA there:

```
docker rm -f ispgrid-waha
systemctl disable --now ispgrid-waha-firewall
```

Its data stays in `/var/lib/ispgrid-waha` until you delete it.

To stop using WAHA without removing it, switch off **Send messages with this provider** on the WAHA card. Messages
already queued fail with "The provider is switched off."

## What it stores and sends

- **On the WAHA server:** the WhatsApp session for the linked number (its keys), on the 3 GB volume. No media and
  almost no chat history.
- **In the panel's database:** the WAHA address, API key and session name (encrypted like the other provider
  secrets), the session's last known state, and the usual Notifications log of each message.
- **Sent to WhatsApp, through WAHA:** the customer's mobile number, the message text and the PDF, when the rule
  attaches one. Nothing else leaves the panel for WAHA.
