# Versions

Change the software and the version of a Minecraft server in a few clicks, and go back if it goes wrong.

Made by [Zrzur](https://zrzur.com), part of [Byteprint](https://github.com/byteprinthq): extensions and a new look for Pterodactyl v2.

![The Versions page: what the server runs now and the software it can change to](art/page.webp)

## What you get

A page "Versions" on every server that starts Java:

- **What runs now**, read from the server file itself and not from what somebody once typed.
- **Paper, Purpur, Folia, Vanilla, Fabric, Mohist, Velocity and Waterfall** with one sentence each on what they are for. Versions with the newest
  finished one first, unfinished ones and snapshots only when you ask, then the build and what is new in it.
- **A summary before anything happens**: the Java it needs and whether the image has it (if not, the server gets another image of its egg), what
  happens to worlds, plugins and mods, what a later reinstall would bring, a backup first if you like.
- **The change itself**: the new file is downloaded and checked while the server still runs. Only then is it stopped, backed up, changed and started
  again. You see every step, can cancel until the files are swapped, and can close the page.
- **Back to the version before.** The old files, the start command, the image and the variables are kept until the next change. If a step fails,
  everything is put back by itself.
- **A history**: what, when, by whom. It is in the activity log of the server too.

### Quilt, NeoForge and Forge

These have an installer that runs code. Versions never runs it in the panel. It sets the version in the variables of an egg and lets the egg's own
install script do the work in its container, as a reinstall does. For that the server needs an egg with the installer: Forge comes with the panel, those for
[NeoForge](https://github.com/pterodactyl/game-eggs/tree/main/minecraft/java/neoforge) and
[Quilt](https://github.com/pterodactyl/game-eggs/tree/main/minecraft/java/quilt) are in the collection of Pterodactyl. What happens to other files is
decided by that script; the ones named here leave them.

## Every feature in pictures

### See what runs and choose other software

The page reads what runs from the server file. Pick the software, then the version and the build, and read what is new in it.

![A chosen version and build of Paper with the list of what is new](art/choose.webp)

### Read the summary first

Before anything happens you see the Java it needs, what happens to worlds and add-ons, and you can ask for a backup first.

![Summary of the change to a newer Paper with worlds, add-ons and a backup switch](art/summary.webp)

### Watch the change

Every step is shown. You can close the page, the change goes on by itself.

![A change to Paper 26.3 at its last step, waiting until the server runs](art/progress.webp)

### See how it ended

When it is done, the page says what is in place and offers the way back.

![Paper 1.21.8 is in place, with a button to go back to Paper 1.21.4](art/outcome.webp)

### Go back

The old files are kept until the next change. A summary says what going back means for worlds and config files.

![Summary of going back to Paper 1.21.4 with a warning about worlds](art/back.webp)

### Read the history

Every change is listed with its result, who did it and when.

![List of earlier changes, two done and one that did not work](art/history.webp)

### Settings for the owner

The owner of the panel chooses the software people may pick and how the lists are kept.

![The settings of Versions in the admin area](art/admin.webp)

### Lists for one egg

On the page of each egg the owner can give it its own software list and name eggs that other servers may move to.

![The Versions fields on the page of an egg](art/egg.webp)

### In Arabic and on a phone

<img src="art/arabic.webp" width="66%" alt="The Versions page in Arabic, from right to left"> <img src="art/phone.webp" width="26%" alt="The Versions page on a phone">

## Install

    byp install https://github.com/byteprinthq/versions

You need Pterodactyl v2 and [byp](https://github.com/byteprinthq/byteprint). Without byp: take the `.byp` file from the newest release, rename it to
`.pteroext` and upload it under Admin, Extensions. The queue worker and the scheduler of the panel have to run, as the panel itself needs them.

## With Plans

With the extension [Plans](https://github.com/byteprinthq/plans) the owner of the panel decides per game and egg where this page is open, which software may be chosen, and whether snapshots, betas and other unfinished builds are offered. This comes on top of the settings below and of the list on the egg: both have to allow it. What runs stays, and the way back is never refused. `tests/plans.php` tries this with a stand-in.

## With other extensions

[Market](https://github.com/byteprinthq/market) uses Versions when a modpack needs other software than the server has. Your own extension can do the same: [docs/for-extensions.md](docs/for-extensions.md).

## Settings

Admin, Extensions, Versions:

| Setting | At the start | |
| --- | --- | --- |
| Software | all | What people can choose |
| Oldest Minecraft version | empty | Older ones are not offered |
| Snapshots | on | Can be shown on request, never offered first |
| Backup is switched on at the start | on | People can switch it off for one change |
| Keep the lists for (hours) | 6 | 1 to 168. If a source does not answer, the last list stays in use and the page says how old it is |

On the page of every egg (Admin, Eggs) there are two more:

- **Software for servers with this egg**: its own list. Empty means the list above.
- **Other servers may move to this egg for**: when somebody changes to this software and their own egg does not fit, the server moves here. Nothing is moved to
  an egg you have not named. A game server becomes a proxy only this way, and Quilt, NeoForge and Forge are reached only this way.
  Values of variables go along where the new egg has the same variable and accepts the value.

## Rights

| Right | |
| --- | --- |
| `ext.versions.view` | See the page |
| `ext.versions.change` | Change and go back |

Changing also needs the rights for what is touched: create, change and delete files; stop and start when the server runs; the image when it has to change;
the startup when variables or the egg change; reinstall for Quilt, NeoForge and Forge; backups for a backup. The summary names what is missing.

## What leaves your panel

The panel asks these for their lists. They see the address of your panel and `Byteprint-Versions/1.0`, nothing about servers or people:

`fill.papermc.io`, `api.purpurmc.org`, `meta.fabricmc.net`, `meta.quiltmc.org`, `piston-meta.mojang.com`, `files.minecraftforge.net`,
`maven.neoforged.net`, `api.mohistmc.com`, `maven.fabricmc.net`

The node downloads the file from `fill-data.papermc.io`, `api.purpurmc.org`, `piston-data.mojang.com`, `launcher.mojang.com` or `mohistmc.com`. The small starter of
Fabric is fetched by the panel from `meta.fabricmc.net`. Browsers of visitors ask none of these. No server file is ever taken from us.

## Good to know

- **Mojang's licence is never accepted for anybody.** If a server has not accepted it, Versions does not start it. You start it in the console, where the panel asks.
- **Checked files.** Paper, Folia, Velocity, Waterfall and Mohist publish SHA-256, Mojang SHA-1, Purpur only MD5. Fabric publishes no sum for the file
  a server gets. It does publish one (SHA-256) for the same starter without a version, so the two are compared file by file: only the one that names the
  version may be added. After the download every jar is read back from the node and has to be the software and version you asked for.
- **Which addresses.** The panel only fetches from the hosts named above, and gives the node only addresses on them, after following every redirect itself.
  The node looks the name up again by itself, so the panel's check against private networks does not cover that download; what limits it is the list of hosts.
- **A right that is taken away** while a change runs ends the change, as long as no file is swapped; everything stays as it was. After that point it
  is brought to an end, because half a change is worse for the server.
- **Large files take their time.** A jar is read back in one go in the queue, up to four minutes, and other work of the same queue worker waits so long. The page never waits for it.
- **A new proxy listens on your port.** After a change to Velocity or Waterfall its config file gets the port of the server; in a file that is
  already there nothing else is changed, and going back gives that line as it was.
- **The world goes along.** Since Minecraft 26.1 Paper keeps a world in another layout than Vanilla, Fabric, Quilt, NeoForge and Forge. When one of
  these comes after Paper, a copy is arranged for it, as [Paper's guide](https://docs.papermc.io/paper/migration/) says; when Paper comes after them it
  rearranges the world itself. Either way the world as it was stays in `world_before_<number>`, and going back brings it back unchanged. It takes as
  much free space again as the world is large, and twice that while it is made; where the disk of the server has not that much, the summary says so
  and nothing happens. Versions never deletes these folders by itself: the page shows how large
  they are and deletes the ones you no longer want, after a question.
- **The Nether and the End come along too.** An older Paper keeps them beside the world (`world_nether/DIM-1`, `world_the_end/DIM1`), the others have them
  inside of it. The copy gets them there; the folders beside it are only read and stay for the way back. When there is no room for such a copy, or the folders are
  laid out in a way Versions does not know, the overworld opens and the other two start new. The summary says so before anything happens, and offers a new
  world with the old folders kept.
- **Worlds do not go back to an older version.** Where the world is not moved as above, the way back brings the old software, not the old worlds. For
  those, restore the backup.
- A server that does not stop within three minutes is not killed. The change ends and nothing is touched.
- The page cannot tell Paper from Purpur when the file is older than Minecraft 1.18; it says Paper.
- Waterfall is no longer developed. It is there for those who still run it.
- Old Forge, NeoForge and Mohist (1.17 to 1.20.4) are given Java 21 at most, if the egg has an image for it.
- Not included: Bedrock, because Mojang has no list of its versions for programs, and Geyser, which is a plugin for most people.
- Old files are in the folder `.versions` of the server and count towards its disk space. One way back is kept, not more.
- If you have switched off remote downloads on a node (`api.disable_remote_download`), only Fabric can be fetched there.
- The panel's own activity page shows its sentences only in English. For any other language it needs the extension [Languages](https://github.com/byteprinthq/languages); the pages of this extension do not.

## Remove it

    docker compose exec panel php artisan versions:forget
    byp remove versions

The first line deletes the old files on the servers and the history. While old files are kept, the removal is refused and names that command. Otherwise the
table goes with the extension. Servers go on with what they run.

## Build it yourself

    byp dev

`tests/units.php`, `tests/sources.php` and `tests/ask.php` run inside a panel; the first lines say how.

## Made by Zrzur

This is part of [Byteprint](https://github.com/byteprinthq), a volunteer project by [Zrzur](https://zrzur.com), the open-source group chat for friends and communities.
Questions and wishes: the issues here, or the [Zrzur server](https://zrzur.cc/zrzur).

## Licence

[PolyForm Perimeter 1.0.0](LICENSE). Copyright (c) 2026 [Zrzur](https://zrzur.com). In plain words (the licence itself is what counts):

- You may use it for free, also on a panel you earn money with.
- You may read the code, change it for yourself, and send changes back.
- You may not sell it, sell a changed version, or offer something in its place, not even for free.
- The notice with our name stays in every copy.
- Parts that came from others keep their own licence. They are named in the file.

The source is open to read; it is not "open source" in the sense of the Open Source Initiative, because of the third point.
