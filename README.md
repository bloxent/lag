# Lag

Why is my Minecraft server slow, and what do I do about it? One page that answers both, from what your own server shows.

Made by [Zrzur](https://zrzur.com), part of [Bloxent](https://github.com/bloxent): extensions and a new look for Pterodactyl v2.

![One tick of a slow server as a bar: creatures and a plugin fill it, and the end reaches out past the 50 milliseconds](art/page.webp)

This is not an official tool. It has nothing to do with Mojang, Microsoft, PaperMC, Purpur or the makers of spark.

## What you get

A page "Lag" on every server that runs Minecraft (Java Edition):

- **Now.** One answer in plain words: fine, sometimes slow, or slow. When the ticks are fine it says so, and that the trouble then lies in the connection or
  in the player's computer.
- **The tick as a picture.** A tick may take 50 milliseconds. You see that time as a bar, filled by what uses it: creatures, hoppers and furnaces, chunks,
  each plugin or mod by its name. What does not fit reaches out past the end. Press a part and you read what it is and what to do.
- **Why.** The causes in the order of their weight, each with what was seen on this server and one thing to do. What is only often a reason elsewhere stands
  apart, as something worth a look.
- **Speed settings.** 30 settings from `server.properties`, `bukkit.yml`, `spigot.yml`, `paper-global.yml`, `paper-world-defaults.yml` and `purpur.yml` as a
  form: what each does, what it costs the players, the value now, the usual one, and our suggestion for this server. Three ready sets.
- **The start of Java.** The flags PaperMC recommends, where your egg lets them in.
- **Before and after.** Measure for some minutes, change something, measure again. The page says when the difference is no more than chance, and when other
  players were there.
- **Slow moments.** A watch notes them. A line shows the last days; press a mark and you see that minute as it was: players, ticks, memory, processor, the log
  around it, and what the slow moments have in common, such as "each time while the world was saved".
- **For administrators.** Which servers are slow right now, and whether the machine itself is full.

In English, Arabic, German, French, Spanish, Russian and Chinese.

## Every feature in pictures

The people, the plugin and the names in the pictures are made up.

### See what fills a tick

The box is the 50 milliseconds. Everything after its end is time the server does not have. With the keyboard you walk from part to part.

![The bar of one tick with its parts, their time and their share](art/page.webp)

### Know why

Each cause says how it was seen. Nothing stands here that this server did not show.

![Causes with their evidence and one thing to do each](art/why.webp)

### Change the settings that matter

Each setting says what it costs the players, so you decide what is worth it.

![Speed settings as a form with the usual value and a suggestion](art/settings.webp)

### See every change before it is written

A ready set only ever makes something lighter than it is now. Comments and lines we do not know stay as they are.

![Dialog listing each setting with its old and its new value](art/changes.webp)

### Bring it back

One press brings the old values back. What somebody changed again since then stays.

![List of what was changed, with a button to bring it back](art/back.webp)

### Compare before and after

Two measurements side by side, with what was changed between them.

The one below is real: the ticks became shorter, but the minutes differed among themselves as much, so the page does not call it a gain.

![Two measurements side by side, and the sentence that there is no clear difference](art/compare.webp)

### See a slow moment again

The line of the last days, and one of its moments with everything that was going on. The days and the log in this picture are made up; the bar comes from a real server.

![A line of the last days with slow moments, and one of them opened](art/moment.webp)

### On a phone, from the right

![The tick as a picture in Arabic on a phone, filled from the right](art/phone.webp)

### Keep an eye on all servers

![The page for administrators: slow servers and how full the machines are](art/admin.webp)

## Install

    blx install https://github.com/bloxent/lag

You need Pterodactyl v2 with PHP 8.4, and [blx](https://github.com/bloxent/bloxent). Without blx: take the `.blx` file from the newest release, rename it to
`.pteroext` and upload it under Admin, Extensions. The queue worker and the scheduler of the panel have to run, as the panel itself needs them.

Seven languages: English, Arabic, German, French, Spanish, Russian, Chinese. The panel takes the word in its menu from the package, so that one stays
English unless the extension [Languages](https://github.com/bloxent/languages) is installed.

The page shows itself where the egg can ask for the EULA of Minecraft, or where the egg is named after one of the programs and starts Java. If yours is none
of these, name your eggs in the settings of the extension.

## Where the numbers come from

| Program | What is asked | What you see |
| --- | --- | --- |
| Paper, Purpur | `spark tps`, else `tps` and `mspt` | Ticks, their length, and after a closer look what fills them |
| Spigot, Forge, NeoForge | their own command, or spark if it is there | Ticks and length. With spark also what fills them |
| Fabric, Quilt | spark if it is there, else `tick query` | The same |
| Minecraft from 1.20.3 | `tick query` | The length. The ticks per second are worked out from it, and the page says so |
| Folia | `tps` | The slowest region |

- **Quiet.** One question at a time, the answer is kept for everybody who looks, and only while somebody looks or the watch is on.
- **Only a total stays a total.** Where a program does not say what fills a tick, the page does not guess. It says what would show more.
- **Nothing leaves your server.** The closer look has spark save its result as a file on the server, reads it and deletes it. It never makes spark upload a
  report, and the page asks no service outside.
- **The profiler of others is left alone.** When somebody uses spark's profiler, the closer look waits for them.

## Settings of the extension

| Setting | At the start | |
| --- | --- | --- |
| Watch | on | Whether people may have servers watched. Switched off, no server is asked by itself |
| Minutes between two looks | 5 | At a server that is fine. A slow one is looked at every minute |
| Days slow moments are kept | 7 | Older ones are deleted by themselves |
| Eggs of Minecraft | empty | Empty: recognised by themselves |

## Rights

| Right | |
| --- | --- |
| `ext.lag.view` | See the page, the causes and the slow moments |
| `ext.lag.measure` | Look closer, measure, switch the watch |
| `ext.lag.settings` | See and change the speed settings |
| `ext.lag.start` | Change the start flags of Java |

All are off for helpers until you give them. On top of these a person needs the rights of the panel for what is touched: files for the settings, startup for
the flags, power for a restart, and the console or the files for lines of the log.

A watch lasts as long as the person who switched it on may do so. If they lose the right or leave, it ends, and somebody else can switch it on again.

## With Plans and Zrzur Bot

`plans.json`: whether a plan includes the watch and the closer look. Without Plans, both are there.

With the extension Zrzur Bot, the owner of a watched server hears when it becomes slow, at most once in six hours.

## What this page does not do

- **Promise a gain.** No setting here says "20 % faster". That depends on your server, and "Before and after" measures it.
- **Change anything by itself.** Every change is shown first and written by a person.
- **Give more memory or processor.** It says when a limit is reached. The limit is set by the owner of the panel.
- **Touch single worlds.** The settings of `paper-world.yml` inside a world stay as they are and win over those of the page.
- **Touch a link or a file with a mistake in it.** The page says so instead.

## Limits, said openly

**Tried with real servers**, on a real panel and a real node: Paper 26.4.1 (Java 25) with about a thousand creatures and a plugin made to be slow, Paper 1.21.11 (Java 21), Purpur
26.4.1, Fabric 26.4.1 with the mod spark 1.10.203, and the plain server 26.4.1 (these three with Java 25). Read there: ticks and their length, what fills a tick through spark, the log.
Changed there: a whole set of settings in three files, a switch in `purpur.yml`, a restart, measurements, and settings brought back. On Purpur the watch noted a slow moment by itself, with
what filled it.

**Tried only with a pretended server** (`tests/game.py`), which answers as real ones did: what several slow moments have in common, the start flags of Java, a server that does not answer or
gives no numbers, files that are links, and a node that answers with an error in the middle of a change.

**Not tried for real**, only written from the documentation of the makers and tested against its examples:

- Folia, Spigot, Forge, NeoForge and Quilt. Also Fabric without the mod spark. The words of their answers may differ in your version. Then the page says that it got no numbers.
- Real players, and many of them. The creatures and the load in our tests were made by commands.
- Java 23 and 24, and ZGC on a server with much memory.

Good to know:

- Which part of a tick belongs to what is worked out from the names spark gives. Work we do not know stands under "Everything else". So does
  work spark itself cannot place: a plugin that did nothing but ask for the time was named in the first minutes after a start and later stood there. Plugins and mods are named as spark
  names them; when one lets the game do the work, the time counts for the game.
- Measured times need a server that has been running for some minutes. The first ones are slow everywhere, and the page says so.
- The three sets and the lines between "fine" and "slow" are our own choice, made from the documentation of PaperMC and Purpur. No number of gain is behind them.
- A setting that names no value of its own, such as "default", is not shown.
- Paper 26.4.1 did not write "Can't keep up!" into its log, not even after a stall of 14 seconds. There the slow moments come from the ticks alone.

## Remove it

    blx remove lag

Removing it clears its tables in the panel's database: slow moments, measurements and the list of changes. If you switched it off first, they stay, for the
next time you install it.

Settings you changed stay as they are. Bring them back first if you want the old ones.

## Tests

    bash tests/run.sh <panel>        units, then every route on a real panel and node with a pretended server

## Made by Zrzur

This is part of [Bloxent](https://github.com/bloxent), a volunteer project by [Zrzur](https://zrzur.com/), the open-source group chat for friends and communities.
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
