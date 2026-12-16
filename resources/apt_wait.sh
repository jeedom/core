#!/bin/bash
# DPkg::Lock::Timeout ne s'applique ni à dpkg lancé directement ni à apt-get update.
timeout=600
waitForLock() {
  # Un fichier de verrouillage peut rester sur disque même quand le verrou est libre.
  while lslocks -nru -o PATH | grep -Eq "$1"; do
    if (( SECONDS >= timeout )); then
      echo "APT ou dpkg toujours occupé. Relancez l'installation plus tard." >&2
      exit 75
    fi
    sleep 1
  done
}

case "$1" in
  configure)
    waitForLock '^/var/lib/dpkg/lock(-frontend)?$'
    exec dpkg --configure -a --force-confdef
    ;;
  update)
    # Laisser APT prendre le verrou lui-même. Ne pas rejouer une erreur de dépôt.
    while true; do
      errors=$(LC_ALL=C apt-get "$@" 2>&1 >&3)
      status=$?
      if (( status == 0 )) || [[ $errors != *"Could not get lock /var/lib/apt/lists/lock"* ]]; then
        [[ -z $errors ]] || echo "$errors" >&2
        exit "$status"
      fi
      if (( SECONDS >= timeout )); then
        echo "$errors" >&2
        exit 75
      fi
      sleep 1
      waitForLock '^/var/lib/apt/lists/lock$'
    done 3>&1
    ;;
  *) exit 2 ;;
esac
