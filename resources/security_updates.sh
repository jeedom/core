#!/bin/sh
set -eu

# Ce fichier est lu après les réglages de l'image et des anciens plugins.
target=/etc/apt/apt.conf.d/99zzzz-jeedom-security-upgrades
case "${1:-}" in
    enable|disable) ;;
    *) exit 2 ;;
esac

work=$(mktemp -d "$(dirname "$target")/.jeedom-security.XXXXXX")
tmp="$work/tmp"
policy="$work/policy"
previous="$work/previous"
auto_config=/etc/apt/apt.conf.d/20auto-upgrades
first_install=false
had_auto_config=false
rollback=false
stop_on_failure=
disable_on_failure=

installed_during_attempt() {
    $first_install || return 1
    # Une installation partielle peut aussi laisser un nouveau 20auto-upgrades.
    command -v unattended-upgrade >/dev/null || { ! $had_auto_config && [ -f "$auto_config" ]; }
}

cleanup() {
    if $rollback; then
        # Rétablir les timers avant de remettre en service l'ancienne politique APT.
        for timer in $stop_on_failure; do
            systemctl stop "$timer" || true
        done
        for timer in $disable_on_failure; do
            systemctl disable "$timer" || true
        done
        if installed_during_attempt; then
            # Sans le paquet, les règles de l'image étaient jusque-là sans effet.
            write_config 0
        elif [ -e "$previous" ] || [ -L "$previous" ]; then
            mv -f "$previous" "$target"
        else
            rm -f "$target"
        fi
    fi
    rm -f "$tmp" "$previous" "$policy"
    rmdir "$work"
}
trap cleanup EXIT
trap 'exit 1' HUP INT TERM

# Sans politique en second argument, seule la surcharge de désactivation est écrite.
write_config() {
    printf 'APT::Periodic::Unattended-Upgrade "%s";\n' "$1" > "$tmp"
    echo 'Unattended-Upgrade::InstallOnShutdown "false";' >> "$tmp"
    if [ -n "${2:-}" ]; then
        cat "$2" >> "$tmp"
    fi
    chmod 0644 "$tmp"
    mv -f "$tmp" "$target"
}

enable_timers() {
    # L’état actuel et l’activation au démarrage sont indépendants.
    for timer in "$@"; do
        states=$(systemctl show --property=ActiveState,UnitFileState "$timer")
        case "$states" in
            *ActiveState=inactive*|*ActiveState=failed*) stop_on_failure="$stop_on_failure $timer" ;;
        esac
        case "$states" in
            *UnitFileState=disabled*) disable_on_failure="$disable_on_failure $timer" ;;
        esac
    done
    systemctl enable --now "$@"
}

if [ "$1" = disable ]; then
    write_config 0
    exit 0
fi

apt-get update || echo "Échec de l’actualisation APT. Tentative avec les index disponibles." >&2
# Un passage sans aucun dépôt de sécurité ne protégerait pas la machine.
. /etc/os-release
if ! LC_ALL=C apt-cache policy | grep -E "release .*o=Debian,.*n=$VERSION_CODENAME(-security)?,.*l=Debian-Security(,|$)" >/dev/null; then
    echo "Aucun dépôt Debian-Security pour $VERSION_CODENAME dans les index APT." >&2
    exit 1
fi

# En cas d'échec, rétablir la surcharge précédente ou laisser la configuration locale s'appliquer.
if [ -e "$target" ] || [ -L "$target" ]; then
    cp -a "$target" "$previous"
fi
if ! command -v unattended-upgrade >/dev/null; then
    first_install=true
    if [ -e "$auto_config" ]; then
        had_auto_config=true
    fi
fi
rollback=true

if $first_install || [ ! -x /usr/sbin/needrestart ]; then
    write_config 0
    DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=l apt-get -o DPkg::Lock::Timeout=60 \
        -y --no-remove --no-install-recommends --no-upgrade install unattended-upgrades needrestart
fi

cat > "$policy" <<'EOF'
APT::Periodic::Enable "1";
APT::Periodic::Update-Package-Lists "1";
APT::Periodic::Download-Upgradeable-Packages "0";
APT::Periodic::AutocleanInterval "7";

// #clear est une directive APT. Les listes d'origines héritées s'ajouteraient aux suivantes.
#clear Unattended-Upgrade::Allowed-Origins;
#clear Unattended-Upgrade::Origins-Pattern;
Unattended-Upgrade::Origins-Pattern {
    "origin=Debian,codename=${distro_codename},label=Debian-Security";
    "origin=Debian,codename=${distro_codename}-security,label=Debian-Security";
};
Unattended-Upgrade::Automatic-Reboot "false";
Unattended-Upgrade::Remove-New-Unused-Dependencies "false";
Unattended-Upgrade::Remove-Unused-Dependencies "false";
EOF

# Les marqueurs de l'image restent utiles si le modèle mémorisé par Jeedom est incorrect.
if [ "${2:-}" = --keep-kernel ] || grep -Eiq '^(atlas|luna|smart)$' /etc/jeedom_board 2>/dev/null ||
    [ -f /etc/update-motd.d/10-armbian-header-jeedomatlas ] ||
    [ -x /usr/libexec/luna-control ] ||
    [ -f /media/boot/multiboot/meson64_odroidc2.dtb.linux ]; then
    cat >> "$policy" <<'EOF'
Unattended-Upgrade::Remove-Unused-Kernel-Packages "false";
Unattended-Upgrade::Package-Blacklist {
    "^linux-image-";
    "^linux-headers-";
    "^linux-modules-";
    "^linux-dtb-";
    "^flash-kernel$";
};
EOF
fi
write_config 0 "$policy"

# Vérifier les réglages effectifs avant d'autoriser la première installation.
# Un fichier chargé plus tard peut par exemple ajouter un autre dépôt.
origins=$(apt-config dump --format '%v%n' Unattended-Upgrade::Allowed-Origins Unattended-Upgrade::Origins-Pattern | sed '/^$/d')
expected=$(sed -n 's/^    "\(origin=.*\)";$/\1/p' "$policy")
if [ -z "$expected" ] || [ "$origins" != "$expected" ] || [ "$(apt-config shell reboot Unattended-Upgrade::Automatic-Reboot/b)" != "reboot='false'" ]; then
    echo "Les réglages APT locaux sont incompatibles avec la politique de sécurité Jeedom." >&2
    exit 1
fi
enable_timers apt-daily.timer apt-daily-upgrade.timer
write_config 1 "$policy"
rollback=false
