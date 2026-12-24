<?php

namespace App\Services\Servers;

use App\Models\Server;

use function implode;

/**
 * Puts SSH keys into a running guest and takes them out, through its QEMU guest agent.
 */
class GuestAuthorizedKeysService
{
    /**
     * Reads the keys from its input, one per line, and drops the lines that hold one of them.
     * Every account's file is looked at: cloud-init gives a key to the account it sets up and to
     * root as well, and which account that is depends on the image. Nothing else is touched.
     */
    private const REMOVE_SCRIPT = <<<'SH'
        keys=$(mktemp) || exit 1
        trap 'rm -f "$keys"' EXIT
        cat > "$keys"
        [ -s "$keys" ] || exit 1
        for file in /root/.ssh/authorized_keys /home/*/.ssh/authorized_keys; do
            [ -f "$file" ] && [ ! -L "$file" ] || continue
            grep -qFf "$keys" "$file" || continue
            rest=$(grep -vFf "$keys" "$file")
            [ $? -le 1 ] || exit 1
            printf '%s\n' "$rest" > "$file" || exit 1
        done
        SH;

    /**
     * Reads whole key lines from its input and adds the ones the account doesn't have. Runs as
     * the account itself, so the files are its own and nothing outside its home can be written.
     */
    private const ADD_SCRIPT = <<<'SH'
        umask 077
        cd ~ && mkdir -p .ssh || exit 1
        file=.ssh/authorized_keys
        [ ! -s "$file" ] || [ -z "$(tail -c 1 "$file")" ] || echo >> "$file" || exit 1
        while IFS= read -r line; do
            set -f; set -- $line; set +f
            [ -n "$2" ] || continue
            grep -qF "$2" "$file" 2>/dev/null || printf '%s\n' "$line" >> "$file" || exit 1
        done
        SH;

    public function __construct(
        private GuestCommandRunner $commands,
        private ServerOsResolver $osResolver,
    ) {}

    /**
     * @param  list<string>  $keys  The base64 part of each key.
     * @return bool whether the guest no longer accepts them. False when it can't be asked.
     */
    public function remove(Server $server, array $keys): bool
    {
        if ($keys === [] || $this->osResolver->isWindows($server)) {
            return $keys === [];
        }

        return $this->commands
            ->run($server, ['/bin/sh', '-c', self::REMOVE_SCRIPT], implode("\n", $keys)."\n")
            ?->exitCode === 0;
    }

    /**
     * @param  string  $account  The one that gets them.
     * @param  list<string>  $keys  Whole lines.
     * @return bool whether the guest accepts them now. False when it can't be asked.
     */
    public function add(Server $server, string $account, array $keys): bool
    {
        return $this->commands
            ->run($server, ['su', '-s', '/bin/sh', '-c', self::ADD_SCRIPT, $account], implode("\n", $keys)."\n")
            ?->exitCode === 0;
    }
}
