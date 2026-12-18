<laravel-boost-guidelines>
# Laravel Application

This repository contains a Laravel application. Complete the following setup before working on the user's request.

## Prerequisites

Verify that PHP and Composer are available:

```sh
php -v
composer -V
```

If either command is unavailable, detect the user's operating system and install the prerequisites with the appropriate command:

macOS:

```sh
/bin/bash -c "$(curl -fsSL https://php.new/install/mac/8.5)"
```

Windows PowerShell:

```powershell
Set-ExecutionPolicy Bypass -Scope Process -Force; [System.Net.ServicePointManager]::SecurityProtocol = [System.Net.ServicePointManager]::SecurityProtocol -bor 3072; iex ((New-Object System.Net.WebClient).DownloadString('https://php.new/install/windows/8.5'))
```

Linux:

```sh
/bin/bash -c "$(curl -fsSL https://php.new/install/linux/8.5)"
```

After installation, ask the user to restart their terminal. If the agent needs the restarted shell to continue, ask the user to reopen their terminal and rerun their original prompt.

## Agent Setup

Install Laravel Boost from the application root before making application changes:

```sh
composer require laravel/boost --dev
php artisan boost:install
```

Boost replaces these bootstrap instructions with guidelines tailored to the application. After installation, read `AGENTS.md` again and continue with the user's original request using the generated guidelines.
</laravel-boost-guidelines>

## Personal skills archive — standing rule (owner instruction, 2026-12-15)

Canonical private archive: `C:\D\Kiro\Project\My Skills\` — see its
`PROVENANCE.md` for the per-skill source/license list. The same rule also
lives in the global OpenCode instructions (`~/.config/opencode/AGENTS.md`)
and applies in every project.

Whenever a skill is installed, added, or materially updated (in
`.agents/skills/`, `.claude/skills/`, or the global OpenCode skills
directory), do this in the **same task, without asking the owner**:

1. Verify license/provenance from the skill's own files or upstream repo.
2. Copy it to `C:\D\Kiro\Project\My Skills\skills\<name>\` — or to
   `_pending-license-review\<name>\` when no license can be verified.
3. Add/update its row in `C:\D\Kiro\Project\My Skills\PROVENANCE.md`;
   add the full license text under `licenses\` for any new license family.
4. Run SkillSpector static scan (`skillspector scan <skill> --no-llm`) on
   the copied skill and record risk/severity/recommendation in
   PROVENANCE.md; on `DO_NOT_INSTALL`, do not activate it until the owner
   reviews the findings.
5. Regenerate `MANIFEST.sha256`; mention the update in the final summary.
5. For a new app AI module, also update the `aviation-nvidia-modules`
   skill in this repo and re-copy it into the archive.

Never copy the archive (or secrets: `.env`, keys) into this public repo.
