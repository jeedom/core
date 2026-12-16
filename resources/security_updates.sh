#!/bin/sh
set -eu

# Ce fichier est lu après les réglages de l'image et des anciens plugins.
target=/etc/apt/apt.conf.d/99zzzz-jeedom-security-upgrades
case "${1:-}" in
    enable|disable) ;;
    *) exit 2 ;;
esac

work=$(mktemp -d "$(dirname "$target")/.jeedom-security.XXXXXX")
tmp="$work/policy"
trap 'rm -f "$tmp" && rmdir "$work"' EXIT
write_config() {
    chmod 0644 "$tmp"
    mv -f "$tmp" "$target"
}

# Ne pas arrêter les timers partagés ni supprimer les fichiers de l'administrateur.
# L'installation du paquet peut elle-même activer les mises à jour dans 20auto-upgrades.
disable_upgrades() {
    cat > "$tmp" <<'EOF'
APT::Periodic::Unattended-Upgrade "0";
Unattended-Upgrade::InstallOnShutdown "false";
EOF
    write_config
}
if [ "$1" = disable ]; then
    disable_upgrades
    exit 0
fi

apt-get update || echo "Échec de l’actualisation APT. Tentative avec les index disponibles." >&2
# Un passage sans aucun dépôt de sécurité ne protégerait pas la machine.
. /etc/os-release
if ! LC_ALL=C apt-cache policy | grep -E "release .*o=Debian,.*n=$VERSION_CODENAME(-security)?,.*l=Debian-Security(,|$)" >/dev/null; then
    echo "Aucun dépôt Debian-Security pour $VERSION_CODENAME dans les index APT." >&2
    exit 1
fi
if ! command -v unattended-upgrade >/dev/null || [ ! -x /usr/sbin/needrestart ]; then
    disable_upgrades
    DEBIAN_FRONTEND=noninteractive NEEDRESTART_MODE=l apt-get -o DPkg::Lock::Timeout=60 \
        -y --no-remove --no-install-recommends --no-upgrade install unattended-upgrades needrestart
fi

cat > "$tmp" <<'EOF'
APT::Periodic::Enable "1";
APT::Periodic::Update-Package-Lists "1";
APT::Periodic::Unattended-Upgrade "0";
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
Unattended-Upgrade::InstallOnShutdown "false";
Unattended-Upgrade::Remove-Unused-Kernel-Packages "false";
Unattended-Upgrade::Remove-New-Unused-Dependencies "false";
Unattended-Upgrade::Remove-Unused-Dependencies "false";
EOF

# Les box à noyau spécifique conservent leurs exclusions. Sur une installation
# Debian standard, le noyau reste éligible aux correctifs de sécurité.
if grep -Eiq '^(atlas|luna|smart)$' /etc/jeedom_board 2>/dev/null ||
    [ -f /etc/update-motd.d/10-armbian-header-jeedomatlas ] ||
    [ -x /usr/libexec/luna-control ] ||
    [ -f /media/boot/multiboot/meson64_odroidc2.dtb.linux ]; then
    cat >> "$tmp" <<'EOF'
Unattended-Upgrade::Package-Blacklist {
    "^linux-image-";
    "^linux-headers-";
    "^linux-modules-";
    "^linux-dtb-";
    "^flash-kernel$";
};
EOF
fi
write_config

# Vérifier les réglages effectifs avant d'autoriser la première installation.
# Un fichier chargé plus tard peut par exemple ajouter un autre dépôt.
origins=$(apt-config dump --format '%v%n' Unattended-Upgrade::Allowed-Origins Unattended-Upgrade::Origins-Pattern | sed '/^$/d')
expected=$(sed -n 's/^    "\(origin=.*\)";$/\1/p' "$target")
if [ -z "$expected" ] || [ "$origins" != "$expected" ] || [ "$(apt-config shell reboot Unattended-Upgrade::Automatic-Reboot/b)" != "reboot='false'" ]; then
    echo "Les réglages APT locaux sont incompatibles avec la politique de sécurité Jeedom." >&2
    exit 1
fi
systemctl enable --now apt-daily.timer apt-daily-upgrade.timer
sed 's/^APT::Periodic::Unattended-Upgrade "0";$/APT::Periodic::Unattended-Upgrade "1";/' "$target" > "$tmp"
write_config
