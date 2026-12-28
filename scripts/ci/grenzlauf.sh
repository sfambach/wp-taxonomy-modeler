#!/bin/bash
# Boundary run (Grenzlauf) on a GitHub runner: the same layout the gate uses in its container — every Taxmod repository a
# sibling under /home/user, WordPress in /home/user/wordpress (the checks' default paths), MariaDB, php -S on :8080.
#
#   grenzlauf.sh layout   <caller-repo> <caller-checkout>   lay out the siblings; the caller comes from its checkout
#   grenzlauf.sh composer <repo> …                          runtime autoloaders (no dev); the modeller from the sibling
#   grenzlauf.sh wordpress <plugin> …                       install WordPress, activate the plugins in order, seed
#   grenzlauf.sh run <shard> <shards> <out> <repo> …        run the scripts/dev/*-check.php of the repos and the shared checks
#                                                           (shared-checks.txt), one shard of them
#   grenzlauf.sh unit <repo> <base-sha>                     php -l on changed files, PHPUnit, design guard (--fail)
#   grenzlauf.sh compare <base-dir> <head-dir> <shards>     new reds of head against base; exit 1 on any, or on a lost shard
set -uo pipefail

ROOT=/home/user
WP=$ROOT/wordpress
MODELLER=$ROOT/wp-taxonomy-modeler
HERE=$(cd "$(dirname "$0")" && pwd)
export WP_ROOT=$WP TAXMOD_ROOT=$MODELLER

# Points the modeller requirement of a module at the sibling checkout, so composer never asks the GitHub API.
path_modeller() {
    php -r '
        $f = $argv[1] . "/composer.json";
        $j = json_decode(file_get_contents($f), true);
        $repos = array_values(array_filter($j["repositories"] ?? [], static fn ($r) => ! str_contains((string) ($r["url"] ?? ""), "wp-taxonomy-modeler")));
        if (isset($j["require"]["sfambach/wp-taxonomy-modeler"]) || isset($j["require-dev"]["sfambach/wp-taxonomy-modeler"])) {
            array_unshift($repos, ["type" => "path", "url" => $argv[2], "options" => ["symlink" => true, "versions" => ["sfambach/wp-taxonomy-modeler" => "dev-main"]]]);
        }
        $j["repositories"] = $repos;
        file_put_contents($f, json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    ' "$1" "$MODELLER"
}

composer_in() { # <dir> <dev|nodev>
    local dir=$1 mode=$2 flags="--no-interaction --no-progress"
    [ "$mode" = nodev ] && flags="$flags --no-dev --optimize-autoloader"
    # Every plugin needs its own autoloader class name, or the second one to load dies on a redeclared class.
    (cd "$dir" && composer config autoloader-suffix "$(basename "$dir" | tr -c 'A-Za-z0-9\n' _)")
    if [ "$dir" != "$MODELLER" ]; then
        path_modeller "$dir"
        if [ -f "$dir/composer.lock" ] && grep -q '"name": "sfambach/wp-taxonomy-modeler"' "$dir/composer.lock"; then
            (cd "$dir" && composer update sfambach/wp-taxonomy-modeler $flags) || return 1
            return 0
        fi
    fi
    (cd "$dir" && composer install $flags)
}

cmd_layout() {
    local caller=$1 checkout=$2
    sudo mkdir -p "$ROOT" && sudo chown "$(id -u):$(id -g)" "$ROOT"
    mv "$checkout" "$ROOT/$caller"
    while read -r repo; do
        [ -z "$repo" ] || [ -d "$ROOT/$repo" ] && continue
        for wait in 5 15 30 0; do
            timeout 120 git -c http.lowSpeedLimit=1000 -c http.lowSpeedTime=30 clone -q --depth 1 "https://github.com/sfambach/$repo.git" "$ROOT/$repo" && break
            rm -rf "${ROOT:?}/$repo"
            [ $wait = 0 ] && { echo "::error::$repo not cloned"; exit 1; }
            sleep $wait
        done
    done < <(grep -v '^#' "$HERE/taxmod-repos.txt")
    for repo in "$ROOT"/*/; do echo "$(basename "$repo") $(git -C "$repo" rev-parse --short HEAD)"; done
}

cmd_composer() {
    composer_in "$MODELLER" nodev || exit 1
    for repo in "$@"; do
        [ "$ROOT/$repo" = "$MODELLER" ] && continue
        composer_in "$ROOT/$repo" nodev || exit 1
    done
}

cmd_wordpress() {
    # The version the live site runs (WP_VERSION overrides): a fresh WordPress release does not slip into the comparison, and a
    # locale package the CDN still serves half-updated (md5 differs from the release hash, 19.12. with 7.2) does not stop the run.
    local wait version=${WP_VERSION:-7.1.5}
    for wait in 10 30 0; do
        wp core download --version="$version" --locale=de_DE --path="$WP" --quiet --force && break
        if [ $wait = 0 ]; then
            echo "::warning::de_DE package of $version refused; en_US core plus the de_DE language pack"
            wp core download --version="$version" --path="$WP" --quiet --force || exit 1
            WP_LANGUAGE_LATER=1
        fi
        sleep $wait
    done
    wp config create --path="$WP" --dbname=wordpress --dbuser=root --dbpass=wp --dbhost=127.0.0.1 --quiet || exit 1
    wp core install --path="$WP" --url=http://127.0.0.1:8080 --title=Taxmod --admin_user=admin --admin_password=admin \
        --admin_email=admin@example.com --skip-email --quiet || exit 1
    if [ -n "${WP_LANGUAGE_LATER:-}" ]; then
        wp language core install de_DE --activate --path="$WP" --quiet || exit 1
    fi
    for plugin in wp-taxonomy-modeler "$@"; do
        local target=$WP/wp-content/plugins/$plugin
        [ -d "$target" ] && continue
        # The real directory lives in plugins/ and the sibling is the link: require_once resolves links, so a check that
        # loads /home/user/<plugin>/… and WordPress loading plugins/<plugin>/… meet in one file; php -S serves no link.
        mv "$ROOT/$plugin" "$target" && ln -s "$target" "$ROOT/$plugin" || exit 1
        wp plugin activate "$plugin" --path="$WP" || exit 1
    done
    if [ -d "$WP/wp-content/plugins/wp_tax_stock" ]; then
        php "$ROOT/wp_tax_stock/scripts/dev/seed-stock.php" "$WP" || exit 1
    fi
    if [ -d "$WP/wp-content/plugins/wp_tax_manufacturing" ]; then
        php "$ROOT/wp_tax_manufacturing/scripts/dev/seed-manufacturing.php" "$WP" || exit 1
    fi
    (php -S 127.0.0.1:8080 -t "$WP" > /tmp/php-server.log 2>&1 &)
    sleep 1
    curl -fsS -o /dev/null http://127.0.0.1:8080/ || { echo "php -S does not answer"; exit 1; }
}

# One check, once more if it fails: a flaky red stays red only if it is red twice.
run_check() { # <check> <log>
    local check=$1 log=$2 rc
    (cd "$(dirname "$(dirname "$(dirname "$check")")")" && timeout 300 php "$check" "$WP") > "$log" 2>&1
    rc=$?
    if [ $rc -ne 0 ]; then
        (cd "$(dirname "$(dirname "$(dirname "$check")")")" && timeout 300 php "$check" "$WP") > "$log.retry" 2>&1
        local again=$?
        [ $again -eq 0 ] && { echo "flaky"; return; }
    fi
    if grep -q -e "establishing a database" -e "Datenbankfehler" "$log" 2>/dev/null; then echo "db"; return; fi
    # A check that stops halfway is no ordinary red (stock-check 20.–22.12.: a fatal hid ~500 lines, and «red on main too» let
    # every PR through). An exit 255, an uncaught error or a timeout is its own state, new against a main that ran to its end.
    local last=$log
    [ -f "$log.retry" ] && last=$log.retry
    if [ $rc -eq 124 ]; then echo "timeout"; return; fi
    if [ $rc -eq 255 ] || grep -q -e "PHP Fatal error" -e "Uncaught " "$last" 2>/dev/null; then echo "aborted"; return; fi
    echo "$rc"
}

# The FAIL lines of a red check, numbers taken out (ids differ between runs): a check red on main hides no new red behind it.
fails_of() { # <log>
    local log=$1
    [ -f "$log.retry" ] && log=$log.retry
    # Only the claim itself: the detail a check appends (« — got …», «(…)» at the end) may list things in another order per run.
    grep -E '^ *FAIL' "$log" 2>/dev/null | sed -E 's/ — .*$//; s/ \([^()]*\)$//; s/[0-9]+/#/g; s/^ +//' | sort -u
}

cmd_run() {
    local shard=$1 shards=$2 out=$3; shift 3
    mkdir -p "$out/logs"
    : > "$out/results.txt"
    local i=0 check name
    for repo in "$@"; do
        for check in "$ROOT/$repo"/scripts/dev/*-check.php; do
            [ -f "$check" ] || continue
            if [ $((i % shards)) -eq "$shard" ]; then
                name="$repo/$(basename "$check")"
                local start=$SECONDS
                local rc
                rc=$(run_check "$check" "$out/logs/${name//\//__}.log")
                mkdir -p "$out/fails"
                [ "$rc" = 0 ] || [ "$rc" = flaky ] || fails_of "$out/logs/${name//\//__}.log" > "$out/fails/${name//\//__}.txt"
                echo "$name $rc $((SECONDS - start))s" | tee -a "$out/results.txt"
            fi
            i=$((i + 1))
        done
    done
    # The shared checks (shared-checks.txt) run in every pull request, sharded like the others.
    while read -r shared; do
        [ -z "$shared" ] && continue
        case " $* " in *" ${shared%%/*} "*) continue ;; esac
        check=$ROOT/$shared
        [ -f "$check" ] || continue
        if [ $((i % shards)) -eq "$shard" ]; then
            name="${shared%%/*}/$(basename "$check")"
            local start=$SECONDS rc
            rc=$(run_check "$check" "$out/logs/${name//\//__}.log")
            mkdir -p "$out/fails"
            [ "$rc" = 0 ] || [ "$rc" = flaky ] || fails_of "$out/logs/${name//\//__}.log" > "$out/fails/${name//\//__}.txt"
            echo "$name $rc $((SECONDS - start))s" | tee -a "$out/results.txt"
        fi
        i=$((i + 1))
    done < <(grep -v '^#' "$HERE/shared-checks.txt")
}

cmd_unit() {
    local repo=$1 base=$2 dir=$ROOT/$1 rc=0
    echo "::group::php -l (changed files)"
    while read -r file; do
        [ -f "$dir/$file" ] || continue
        php -l "$dir/$file" > /dev/null || { echo "::error file=$file::php -l fails"; rc=1; }
    done < <(git -C "$dir" diff --name-only "$base" HEAD -- '*.php')
    echo "::endgroup::"
    echo "::group::PHPUnit"
    if [ -f "$dir/phpunit.xml.dist" ] || [ -f "$dir/phpunit.xml" ]; then
        composer_in "$dir" dev && (cd "$dir" && php vendor/phpunit/phpunit/phpunit) || { echo "::error::PHPUnit red"; rc=1; }
    fi
    echo "::endgroup::"
    echo "::group::Design guard"
    # The rules the whole Taxmod code keeps (design-guard-check); red counts only if main is green.
    if ! php "$MODELLER/scripts/dev/design-guard-check.php"; then
        local head
        head=$(git -C "$dir" rev-parse HEAD)
        git -C "$dir" checkout -q "$base"
        if php "$MODELLER/scripts/dev/design-guard-check.php" > /dev/null; then
            echo "::error::design guard red (green on main)"; rc=1
        else
            echo "::warning::design guard red on main too"
        fi
        git -C "$dir" checkout -q "$head"
    fi
    echo "::endgroup::"
    exit $rc
}

cmd_compare() {
    local base=$1 head=$2 shards=${3:-1} summary=${GITHUB_STEP_SUMMARY:-/dev/stdout}
    # Every shard of both sides must have reported; a shard lost in setup would drop its checks silently.
    local missing="" side shard
    for side in base head; do
        for shard in $(seq 0 $((shards - 1))); do
            [ -f "${!side}/grenzlauf-$side-$shard/results.txt" ] || missing="$missing $side/$shard"
        done
    done
    if [ -n "$missing" ]; then
        echo "## Grenzlauf: setup failed, no results from shard(s):$missing (re-run failed jobs)" >> "$summary"
        echo "new_red=setup" >> "${GITHUB_OUTPUT:-/dev/null}"
        return 1
    fi
    sort -u "$base"/*/results.txt 2>/dev/null | awk '{print $1, $2}' > /tmp/base.txt
    sort -u "$head"/*/results.txt 2>/dev/null | awk '{print $1, $2}' > /tmp/head.txt
    local new=0
    {
        echo "## Grenzlauf: PR against main"
        echo
        echo "| Check | main | PR |"
        echo "|---|---|---|"
        while read -r name rc; do
            local was
            was=$(awk -v n="$name" '$1 == n {print $2}' /tmp/base.txt)
            was=${was:-none}
            if [ "$rc" != 0 ] && [ "$rc" != flaky ]; then
                local file=${name//\//__}.txt added
                # The FAIL lines the PR has and main had not; a check that stopped where main ran through is new as a whole.
                added=$(comm -13 <(cat "$base"/*/fails/"$file" 2>/dev/null | sort -u) <(cat "$head"/*/fails/"$file" 2>/dev/null | sort -u) | wc -l)
                if [ "$was" = 0 ] || [ "$was" = flaky ] || [ "$was" = none ]; then
                    echo "| **$name** | $was | **$rc (NEW RED)** |"
                    new=$((new + 1))
                elif { [ "$rc" = aborted ] || [ "$rc" = timeout ]; } && [ "$was" != "$rc" ]; then
                    echo "| **$name** | $was | **$rc (NEW: stopped halfway)** |"
                    new=$((new + 1))
                elif [ "$added" -gt 0 ]; then
                    echo "| **$name** | $was | **$rc (NEW RED: $added more FAIL line(s) than main)** |"
                    new=$((new + 1))
                else
                    echo "| $name | $was | $rc (red on main too) |"
                fi
            elif [ "$was" != 0 ] && [ "$was" != flaky ] && [ "$was" != none ]; then
                echo "| $name | $was | $rc (now green) |"
            elif [ "$rc" = flaky ]; then
                echo "| $name | $was | flaky (green on retry) |"
            fi
        done < /tmp/head.txt
        echo
        echo "Checks: $(wc -l < /tmp/head.txt) · green: $(grep -c ' 0$' /tmp/head.txt) · new red: $new"
    } >> "$summary"
    echo "new_red=$new" >> "${GITHUB_OUTPUT:-/dev/null}"
    [ $new -eq 0 ]
}

sub=${1:-}; shift || true
case "$sub" in
    layout|composer|wordpress|run|unit|compare) "cmd_$sub" "$@" ;;
    *) sed -n '2,12p' "$0"; exit 2 ;;
esac
