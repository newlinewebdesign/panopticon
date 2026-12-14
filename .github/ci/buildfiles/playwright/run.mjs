/**
 * `run.mjs install` installs Chromium; anything else goes to the Playwright CLI, in the current folder.
 */
import {spawnSync} from "node:child_process";
import {createRequire} from "node:module";
import {dirname, resolve} from "node:path";

const args = process.argv.slice(2);
const cli  = resolve(dirname(createRequire(import.meta.url).resolve("@playwright/test/package.json")), "cli.js");
const run  = spawnSync(process.execPath, [cli, ...(args[0] === "install" ? ["install", "chromium"] : args)], {stdio: "inherit"});

process.exit(run.status ?? 1);
