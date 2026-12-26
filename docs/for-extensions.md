# For other extensions

Your extension can ask Versions for a change of software, follow it and take it back. The rights of the person are checked by Versions each time, so nobody
can do more through your extension than on the page of Versions itself.

Copy [share/Versioned.php](../share/Versioned.php) into your extension and put your namespace in place of `__NAMESPACE__`. Use `\Versions\Versions` only when
`Versioned::there()` says `yes`. `old` means that Versions is there, but too old to be asked.

    if (Versioned::there() === 'yes') {
        $plan = \Versions\Versions::plan($server, $user, ['software' => 'fabric', 'version' => '1.21.1', 'build' => null, 'world' => 'along'], 'yours');
        if ($plan['stops'] === [] && $plan['rights'] === []) {
            $id = \Versions\Versions::begin($server, $user, [...], 'yours');
        }
    }

| Ask | Answer |
| --- | --- |
| `plan(server, user, want, by)` | What the change would mean. Nothing is touched. `stops`: what stands in the way, with a code and a sentence. `rights`: what the person lacks |
| `begin(server, user, want, by)` | Starts it, the answer is its number. Throws `\Versions\Refused`, `\Versions\SourceDown`, or 403 |
| `look(server, id)` | `status` is running, done, failed or cancelled. After failed and cancelled the server is as before |
| `cancel(server, user, id)` | False when it is too late |
| `undoable(server, id)`, `planBack(...)`, `back(server, user, id, by)` | Takes the last change of a server back |
| `eggMissing(server, software)` | `none`: no egg has the installer of that software. `closed`: one has it, but the owner has not opened it for other servers |
| `hold(server, by, minutes)`, `release(server, by)` | While your work goes on, nobody else changes the software of this server |

`want` takes `software` (paper, folia, purpur, vanilla, fabric, quilt, neoforge, forge, mohist, velocity, waterfall), `version`, `build` (null: the one its makers recommend) and `world`:

- `along`: the world as it is now is kept under another name, and a copy goes on.
- `fresh`: the world is kept, and a new one begins.
- `as_is`: the world is only touched where the software makes that necessary.

`by` is the id of your extension. It has to be the same in `hold()` and in everything you ask while you hold the server.

The work itself runs in the queue of the panel. Stop the server first if it should stay off afterwards. Names and meanings stay as they are; new keys may be added.
