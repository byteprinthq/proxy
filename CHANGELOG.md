# Changelog

## 1.1.0

- **Please try the tunnel on one name first:** it was tested against a made-up Cloudflare that answers as its documentation says, never with the real one. Domains that lead straight to the machine work as before
- Cloudflare Tunnel: a web address without an open port on the machine. The owner connects an account once and runs one command on a node; people choose "Through Cloudflare" and need no DNS record
- The token is kept encrypted and never shown again. The machine only gets the key of its own tunnel, with a code that works once
- Records at Cloudflare that are not ours are never changed. Removing a name, a server or the extension takes ours away
- A server that moves to another node with a tunnel takes its name along; the old tunnel lets go of it first
- The command for a machine is only given over https, and taking the program off a machine needs no download
- What could not be taken away at Cloudflare is noted and tried again; once an hour every tunnel is compared with the list of the panel
- While Cloudflare is silent, the pages come within a few seconds and say so. A tunnel that was deleted there shows as not set up, and names whose tunnel was taken away say so at once
- A wrong IP address in the settings is explained in the language of the panel's reader
- After a move the port is only looked for on the new node, not on one the server still holds on the old one

## 1.0.3

- Byteprint is called Bloxent now, and its command `byp` is `blx`. Only the name changes: your settings and your data stay as they are
- The line "Bloxent by Zrzur" stands on every page of this extension and has to stay: without it the extensions of Bloxent stop until it is back. The panel goes on, and nothing is deleted or sent
- A fingerprint of its own shows that the extension is ours
- The TXT record that proves a domain is `_bloxent.<your domain>` with `bloxent=<code>` now. The one from before, `_byteprint.<your domain>`, counts as before, so nobody has to change a record

## 1.0.2

- Every page of the panel starts faster: the addresses of Web Domains are only read when somebody asks for them

## 1.0.1

- Before a domain is added, the ports for web domains are looked at: when another program of the machine holds them, a plain sentence says which port is held, what to do, and the command that shows which program it is (needs the program on the node 1.3.2)
- Changes to a domain are no longer lost by the Escape key or a press beside the window.
- The list of Cloudflare's addresses comes from Cloudflare itself, once a day; without an answer the last good one stays.

## 1.0.0

- Domains with certificates in front of the ports of a server, switched on when DNS shows whose they are: by a change of the record, or by a TXT record where that is not enough
- Names below a domain of somebody else need his word
- Limits for new certificates: for each domain, person and node
- `www`, a password for the page, own response headers, pause
- Own pages for visitors, in their language, while a domain is paused or nothing answers (with Node 1.1.0 on the machine)
- For the owner: limits, eggs, nodes, blocked and own domains, one list of all
- Work in the background no longer lets the memory of the panel's queue grow from hour to hour
