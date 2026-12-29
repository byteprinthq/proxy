# Web Domains

A map, a shop or a website on a game server gets its own address with https, such as `map.example.com`, instead of a number with a port.

Made by [Zrzur](https://zrzur.com), part of [Bloxent](https://github.com/bloxent): extensions and a new look for Pterodactyl v2.

![The page Web Domains of a server with one domain that works and one that still needs its record](art/page.webp)

## What you get

**For the people with a server**, a page "Web Domains":

- Type a domain, choose the port it leads to, and copy the one DNS record that is needed.
- Watch the check in plain words: no record yet, leads somewhere else, a second record in the way, not known everywhere yet, a proxy such as Cloudflare in front.
- As soon as the record is right, the domain is switched on by itself: certificate, redirect from http to https and websockets need nothing more.
- `www` as well, a password for the whole page, own response headers, pause, another port, remove.
- See whether something answers behind the address, and until when the certificate is valid.
- Where the owner has set it up, choose **Through Cloudflare**: then no record is needed, and the port need not be open to the internet.

**For the owner**, Admin, Web Domains:

- All domains with search, what is wrong with each, try again and remove.
- The state of every node.
- Who may use it: eggs, nodes, domains for each server.
- A tunnel to Cloudflare for each node, for machines without an open port 80 and 443.
- Blocked domains, own domains only for administrators, and own domains everybody may take a name on.

## Every feature in pictures

### Add a domain

Type the domain and choose the port it leads to.

![The form with map.example.com and the port it leads to](art/form.webp)

### Set one record

The page shows the DNS record to set, with a button to copy each part. The domain is switched on by itself when the record is right.

![The record to set for map.example.com](art/waiting.webp)

### Change how it behaves

Another port, a password for the whole page, or own response headers.

![The settings of a domain](art/settings.webp)

### See all domains

All domains with their state, and the state of every node.

![The page for the owner with the node and two domains](art/admin.webp)

### Decide who may use it

Which eggs and nodes, how many domains for each server and how many new certificates.

![The rules in the administration](art/rules.webp)

### Choose the way

Straight to the machine, or through Cloudflare. Then the address works at once and needs no record of your own.

![The form with both ways, Through Cloudflare chosen, and the domains a name can be on](art/way.webp)

### Connect Cloudflare

One token for the account, one tunnel for each node.

![Cloudflare Tunnel in the administration with the account, its domain and a connected node](art/tunnel.webp)

### Set up a machine

One command, once. The page shows when the machine is connected.

![The command for the machine of a node](art/command.webp)

### In Arabic and on a phone

<img src="art/arabic.webp" width="66%" alt="The page Web Domains in Arabic, from right to left"> <img src="art/phone.webp" width="26%" alt="The page on a phone">

## Install

You need Pterodactyl v2 and the extension **Node** with its program on the machine of each node, set up for domains with Caddy
(its documentation says how).

**In the panel.** Download the `.pteroext` file of the [newest release](https://github.com/bloxent/proxy/releases/latest). In the admin area open **Extensions**, press **Install**,
choose the file and tick **Enable after install**. For an update do the same with the newer file; the panel asks before it replaces the old one.

**With one press.** Our page [Bloxent](https://github.com/bloxent/bloxent#install) in the admin area lists all our extensions, installs and updates them, and goes back when
you do not like a version. You bring it into the panel once.

**With one line.** [blx](https://github.com/bloxent/bloxent) is our tool for the machine the panel runs on. It installs, updates and takes back:

    blx install https://github.com/bloxent/proxy

Ports 80 and 443 of the machine have to be free and reachable from the internet. While another program holds one of them, the page says so and gives the command that shows which one (`sudo ss -ltnp 'sport = :443'`). The queue worker and the scheduler of the panel have to run, as the panel
itself needs them.

Let's Encrypt can write to you when something is wrong with your certificates. Your email address goes into the settings of the program on the machine, `config.toml`:

    [proxy]
    email = "you@example.com"

Seven languages: English, Arabic, German, French, Spanish, Russian, Chinese. The panel takes the word in its menu from the package, so that one stays
English unless the extension [Languages](https://github.com/bloxent/languages) is installed.

## Settings

| Setting | At the start | |
| --- | --- | --- |
| People can add domains | on | Off: the domains that exist go on working |
| Eggs | all | New domains only for servers with these |
| Nodes | all | On other nodes, existing domains are switched off, too |
| Domains for each server | 3 | 0: no limit |
| New certificates a week for each domain | 40 | Let's Encrypt allows 50 for a domain with all names below it |
| New certificates an hour and a day for each person | 5 and 15 | Over all servers of the person |
| New certificates an hour and a day for each node | 50 and 300 | Let's Encrypt allows 300 in three hours for an account, which is a node |
| Always ask for a TXT record | off | See "Whose domain is it?" |
| Your domains, open to all | none | Everybody may take a free name directly below, without a proof |
| Your domains, only for administrators | none | |
| Blocked domains | none | With everything below; `*` stands for anything |
| Public address of a node | from its name | For nodes behind NAT or with several addresses |
| Name server to ask | that of the machine | |
| Address of the Docker network | 172.18.0.1 | Only for the tunnel, see "Good to know" |

The names of the panel and of the nodes are always refused. If the extension Subdomains is installed, its domains count as yours, and a server may use the names it has there for its web page.

## Whose domain is it?

A domain is switched on only when somebody has shown that it is his:

- **It did not lead to the node when it was added, and then does.** Whoever can change the record has the domain. For most people this is all: add the domain, set the record.
- **Otherwise it needs the TXT record the page shows**, and the page says in one sentence why. This is so when the domain led here already, when somebody else here used it within the last
  30 days, when two people ask for the same one, and when nobody can tell where it leads: behind a proxy such as Cloudflare, with a record for `*`, with several nodes on one address, or
  when its name server did not answer. The TXT record counts only when the name servers of the domain itself say it.
  It is called `_bloxent.<your domain>` with the text `bloxent=<code>`. Until 1.0.2 it was `_byteprint.<your domain>` with `byteprint=<code>`. That one counts as before: leave it as it is.

You can ask for the TXT record always. A TXT record wins against a server that has none; the person who had the domain is told by mail and in the activity log of the server.

A name below a domain that somebody else has proved, such as `shop.example.com` below `example.com`, needs his word, one click on the page of his server, or the TXT record at `example.com`.

Every name exists once over all nodes. If a domain leads somewhere else for three days, it is switched off here. A domain nobody proved is removed after 14 days.

Names with letters of several scripts in one part, made to look like others, are refused. For other names that are not in Latin letters, the pages also show the form that begins with `xn--`.

## Without an open port: Cloudflare Tunnel

For a machine behind a home router, or one whose address nobody is to see. The names have to lie in a domain of your Cloudflare account.

1. At Cloudflare, make an API token with *Account, Cloudflare Tunnel, Edit*, *Zone, Zone, Read* and *Zone, DNS, Edit*, limited to the domains you want to use.
2. Put it in under Admin, Web Domains, **Cloudflare Tunnel**. It is kept encrypted and never shown again; a new one takes its place, or you disconnect.
3. Press **Set up** beside a node and run the command on its machine. It installs `cloudflared` as a service of its own, `bloxent-tunnel`. The command works once, for a few minutes, and compares the script with its sum before root runs it. A panel without https shows none: root would run whatever somebody on the way puts there. Only `localhost` is let through.
4. Put the domain into *Own domains* and open it for everybody, or use names of the extension [Subdomains](https://github.com/bloxent/subdomains). People then see the choice when they add a name.

The page makes the record at Cloudflare and takes it away again. A record that is there already and leads elsewhere is never changed. When a server moves to a node with a tunnel, its name goes along: the old tunnel lets go of it first. A record you turn to another end yourself is yours from then on and is not deleted. When Cloudflare is away while a domain is deleted by force, the panel keeps a note and takes the record away later. Once an hour every tunnel is compared with the list here, so names added to it by hand at Cloudflare go again.
A paused name and a suspended server answer 503. The node needs no Caddy and not the program of the extension Node for this.

What does not go through a tunnel: a password for the page, own response headers, `www` as a second name, and names more than one part below the domain, because the certificate Cloudflare gives every
account covers only one.

## Rights

| Right | |
| --- | --- |
| `ext.proxy.view` | See the domains and their state |
| `ext.proxy.update` | Add, change, pause and remove, together with the panel's right to see allocations |

Every change is in the activity log. A password is stored only as a bcrypt hash and never sent to a browser.

## What leaves your panel

- DNS questions for the domains people type, from the panel to your name server and to the name servers of these domains.
- The names of the domains, from the node to Let's Encrypt, for the certificate. Certificates are listed publicly, so anybody can find these names.
- With a tunnel: to Cloudflare the names, the ports they lead to on the machine, and every visit to them. Cloudflare sees the traffic unencrypted, as with everything behind its proxy. The machine keeps the key of its own tunnel in `/etc/bloxent-tunnel/key`, for root only.

## Good to know

- **It was tested with certificates of Caddy's own authority and of Pebble, a test server that speaks like Let's Encrypt, not with Let's Encrypt itself.** Please try one real domain before you tell people.
- A domain whose CAA record allows only another certificate authority is not tried: the page says so.
- The certificate of a removed domain stays on the node. Nothing is served with it any more. Caddy, which holds it, cannot be told to
  delete one certificate; it removes it by itself 14 days after it has run out (at most about 104 days with Let's
  Encrypt). It lies in Caddy's own folder, which the other programs of Node and the game servers cannot read. Added again in that
  time, the domain uses it and no new one is asked for. Removing Node from the machine takes all certificates away.
- A certificate that does not come within 20 minutes is given up, so that the limits of Let's Encrypt are kept. The next tries are after 1, 6 and 24 hours, then only when somebody asks for it.
- **The tunnel was never tried with the real Cloudflare.** We had no account for it. What was tried: the panel, its worker and a node with Wings against a made-up Cloudflare on our test machine that answers as its documentation says, over https, also
  silent, refusing and with the tunnel deleted there; and the command for the machine on Debian 13, with a stand-in for `cloudflared`. What was not: a real token and its rights, the real `cloudflared` with the
  limits its service has, Cloudflare's certificates, and how websockets and large files pass. Try one name before you tell people.
- Only the account of the owner can be connected. With the token of somebody else, that person could lead names to anything the machine reaches.
- Ports that Wings binds to 127.0.0.1 are reached at the address of the Docker network, 172.18.0.1. If yours is another one, change it under the rules.
- How a domain behaves with the proxy of Cloudflare switched on was not tried with the real Cloudflare. "DNS only" is the simple way.
- Domains lead only to ports of the server. When a port is taken away, the domain is switched off; the main port and a moved server are followed.
- While a domain is paused or its server is suspended, visitors read "This page is paused", and when nothing listens on the port, "The program behind this address does not answer", in their
  language. The program of Node has to know this (it says so in `info()`, `closed` and `silent`). With an older one they see an error of their browser or a bare 502.
- When a server is deleted, its domains are taken off the node within seconds by the queue, or within a minute by the scheduler, and when the node is away, as soon as it answers again.
- It repairs itself: what is due is looked at every minute, everything else every six hours. `php artisan proxy:repair --all` does it now.
- **How often somebody may try the password of a page is not limited.** The question comes from Caddy on the node, which does not count wrong tries. Choose a long password.
- What people do goes to the queue of the panel, and the page shows when it is done, usually within seconds. Without a running queue worker it takes up to a minute.
- Every ten minutes the names on the nodes are compared with the list. Names of ours that nobody knows any more, for example after "Forget it", are taken off. Names that something else put
  there are not touched.
- Map plugins and bots cannot open a page that asks for a password.

## Remove it

    blx off proxy

takes all domains off the nodes and keeps the list. Switched on again, they come back.

    blx remove proxy

takes them off the nodes and deletes the list as well. If you switched it off before you remove it, nobody of ours is there to tidy up: the seven tables that begin with `proxy_` stay in the database, and an install later goes on with them. Tunnels stay at Cloudflare then, too: press **Disconnect** before, or delete them in your account. Entries in the activity log stay in every case.
A node that does not answer at that moment keeps its names until the server is deleted. The DNS records belong to the people; they remove them themselves.

Tunnels at Cloudflare and their records are deleted with it. On each machine that had one, the page shows the command for the rest beforehand. It only stops the service and deletes its files; nothing is downloaded for it.
What Cloudflare does not let go at that moment stays there: delete it in your account. The log of the panel names each tunnel.

## Build it yourself

    blx dev

`tests/own.sh up` makes a test panel with a node, `again` installs this extension on it, `down` takes everything away. `tests/up.sh <panel>` starts a name server for `.test` beside a test panel, `tests/run.sh <panel> units` and `panel` run the tests, `tests/down.sh <panel>` takes it away.
For the tunnel, `tests/cloud/up.sh <panel>` starts a made-up Cloudflare beside it, `tests/run.sh <panel> tunnel` runs the test, `tests/cloud/machine.sh` tries the command on a machine with systemd, and `tests/cloud/down.sh <panel>` takes it away.
`tests/alone.sh` needs none of this: it runs in one container without a network. NODE is the folder of the extension Node. `tests/tunnel-live.php` tries one name with a real account at Cloudflare; its first lines say how.
Never do this with a panel in use.

## Work of others

`data/public_suffix_list.dat` is the [Public Suffix List](https://publicsuffix.org/), version 2026-12-22, unchanged, under the Mozilla Public License 2.0 (https://mozilla.org/MPL/2.0/). It
says which endings, such as `co.uk`, nobody owns. The numbers of Let's Encrypt are from [its documentation](https://letsencrypt.org/docs/rate-limits/) of 5 August 2026.

Everything else: the licence below. By Zrzur.

## Made by Zrzur

This is part of [Bloxent](https://github.com/bloxent), a volunteer project by [Zrzur](https://zrzur.com), the open-source group chat for friends and communities.
Questions and wishes: the issues here, or the [Zrzur server](https://zrzur.cc/zrzur).

## Licence

[PolyForm Perimeter 1.0.0](LICENSE). Copyright (c) 2026 [Zrzur](https://zrzur.com). In plain words (the licence itself is what counts):

- You may use it for free, also on a panel you earn money with.
- You may read the code, change it for yourself, and send changes back.
- You may not sell it, sell a changed version, or offer something in its place, not even for free.
- The notice with our name stays in every copy.
- Parts that came from others keep their own licence. They are named in the file.

The source is open to read; it is not "open source" in the sense of the Open Source Initiative, because of the third point.

The line "Bloxent by Zrzur" has to stay visible. Where it is removed or hidden, the extensions of Bloxent stop until it is back. The panel, its servers and its files are not touched, and nothing is sent to us. Other changes to the code are allowed as the license says.
