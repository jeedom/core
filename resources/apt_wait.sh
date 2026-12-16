#!/bin/bash
# Seules les attentes de verrou sont débitées. Les commandes restent sans limite de durée.
timeout=600
daily=/var/lib/apt/daily_lock
remaining=$((timeout * 100))

# Horloge monotone en centièmes de seconde, y compris si la box ajuste sa date.
readClock() {
  local uptime
  read -r uptime _ < /proc/uptime || exit 1
  now=$((10#${uptime/./}))
}

if [[ $1 == run ]]; then
  shift
  [[ -d /var/lib/apt ]] || exec /bin/bash "$@"
  sudoCmd=()
  (( EUID == 0 )) || sudoCmd=(sudo)
  if [[ ! -e $daily ]]; then
    "${sudoCmd[@]}" touch "$daily" || exit 1
  fi
  exec 9<"$daily" || exit 1
  # Créer le compteur à l'exécution, y compris si le lancement passe par at.
  budget=$("${sudoCmd[@]}" mktemp /run/jeedom-apt.XXXXXXXX) || exit 1
  trap '"${sudoCmd[@]}" rm -f -- "$budget"' EXIT
  if ! flock -n 9; then
    echo "Attente du verrou quotidien APT..." >&2
    readClock
    start=$now
    flock -w "$timeout" -E 75 9 || exit $?
    readClock
    remaining=$((remaining - now + start))
    (( remaining > 0 )) || exit 75
  fi
  echo "$remaining" | "${sudoCmd[@]}" tee "$budget" >/dev/null || exit 1
  # Le parent conserve le verrou, les démons lancés par les dépendances ne l'héritent pas.
  JEEDOM_APT_BUDGET="$budget" /bin/bash "$@" 9>&-
  exit $?
fi

# Le chemin est passé en argument, car sudo filtre les variables d'environnement.
budget=$1
shift
if [[ -n $budget ]]; then
  [[ $budget =~ ^/run/jeedom-apt\.[a-zA-Z0-9]{8}$ && -f $budget ]] || exit 75
  read -r remaining < "$budget" || exit 75
  [[ $remaining =~ ^[0-9]+$ ]] || exit 75
fi

# Ne relancer APT qu'une fois le verrou libéré, y compris sur les petites box.
waitForLock() {
  readClock
  local deadline=$((now + remaining)) delay=1
  echo "Attente d'un verrou APT/dpkg. Il reste $(((remaining + 99) / 100)) s." >&2
  while true; do
    if (( remaining < 100 )); then
      printf -v delay '0.%02d' "$remaining"
    fi
    sleep "$delay"
    readClock
    remaining=$((deadline - now))
    (( remaining > 0 )) || exit 75
    lslocks -nru -o PATH | grep -Eq "$1" || break
  done
  if [[ -n $budget ]]; then
    echo "$remaining" > "$budget" || exit 75
  fi
}

case "$1" in
  node)
    JEEDOM_APT_BUDGET="$budget" exec /bin/bash "$(dirname "$0")/install_nodejs.sh"
    ;;
  configure)
    locks='^/var/lib/dpkg/lock(-frontend)?$'
    if lslocks -nru -o PATH | grep -Eq "$locks"; then
      waitForLock "$locks"
    fi
    exec dpkg --configure -a --force-confdef
    ;;
esac

# APT ne distingue pas un verrou occupé des autres erreurs (code 100).
# Désactiver son attente interne pour compter uniquement les pauses avant une nouvelle tentative.
lockError='^E: Could not get lock (/var/lib/dpkg/lock(-frontend)?|/var/lib/apt/lists/lock|/var/cache/apt/archives/lock)([. :]|$)'
while true; do
  errors=$(LC_ALL=C apt-get -o DPkg::Lock::Timeout=0 "$@" 2>&1 >&3)
  status=$?
  if (( status != 100 )) || ! grep -Eq "$lockError" <<< "$errors"; then
    [[ -z $errors ]] || printf '%s\n' "$errors" >&2
    exit "$status"
  fi
  if [[ $1 == update ]]; then
    waitForLock '^/var/lib/apt/lists/lock$'
  else
    waitForLock '^(/var/lib/dpkg/lock(-frontend)?|/var/cache/apt/archives/lock)$'
  fi
done 3>&1
