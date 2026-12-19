#!/bin/bash
# Une installation partage 600 s d'attente entre apt-daily, dpkg et apt-get.
# Le fichier contient le temps restant en centièmes de seconde, hors travail des paquets.
timeout=600
remainingCs=$((timeout * 100))
daily=/var/lib/apt/daily_lock
dpkgLocks='/var/lib/dpkg/lock(-frontend)?'
listLock='/var/lib/apt/lists/lock'
archiveLock='/var/cache/apt/archives/lock'
lockError="^E: Could not get lock ($dpkgLocks|$listLock|$archiveLock)([. :]|$)"

# L'horloge de la box peut être remise à l'heure pendant l'installation.
uptimeCs() {
  local uptime
  read -r uptime _ < /proc/uptime || exit 1
  echo "$((10#${uptime/./}))"
}

# Le sous-shell garde le verrou quotidien et libère son compteur en sortie.
runInstallation() (
  [[ -d /var/lib/apt ]] || exec /bin/bash "$@"
  # Installation lancée depuis une autre (pré-install qui installe un plugin) : un parent tient déjà le verrou.
  # Le compteur n'existe que tant que ce parent tourne. Le partager plutôt que d'attendre son propre parent.
  if [[ ${JEEDOM_APT_BUDGET:-} =~ ^/run/jeedom-apt\.[a-zA-Z0-9]{8}$ && -f $JEEDOM_APT_BUDGET ]]; then
    exec /bin/bash "$@"
  fi
  sudoCmd=()
  (( EUID == 0 )) || sudoCmd=(sudo)
  if [[ ! -e $daily ]]; then
    "${sudoCmd[@]}" touch "$daily" || exit 1
  fi
  exec 9<"$daily" || exit 1
  if ! flock -n 9; then
    [[ -z ${JEEDOM_PACKAGE_PROGRESS:-} ]] || echo "0 apt-wait" > "$JEEDOM_PACKAGE_PROGRESS"
    echo "Attente du verrou quotidien APT..." >&2
    start=$(uptimeCs) || exit 1
    flock -w "$timeout" -E 75 9 || exit $?
    now=$(uptimeCs) || exit 1
    remainingCs=$((remainingCs - (now - start)))
    (( remainingCs > 0 )) || exit 75
  fi

  budget=$("${sudoCmd[@]}" mktemp /run/jeedom-apt.XXXXXXXX) || exit 1
  trap '"${sudoCmd[@]}" rm -f -- "$budget"' EXIT
  echo "$remainingCs" | "${sudoCmd[@]}" tee "$budget" >/dev/null || exit 1
  # Les démons lancés par les dépendances ne doivent pas hériter du verrou.
  JEEDOM_APT_BUDGET="$budget" /bin/bash "$@" 9>&-
)

# Les scripts générés ont un troisième argument, vide pour le Core.
runPackage() (
  local mode=$1 script=$2
  export JEEDOM_PACKAGE_PROGRESS="$3"
  if [[ -n $JEEDOM_PACKAGE_PROGRESS ]]; then
    trap 'rm -f -- "$script" "$JEEDOM_PACKAGE_PROGRESS"' EXIT
    echo "0 prepare" > "$JEEDOM_PACKAGE_PROGRESS"
  elif [[ $mode == run-temporary || $# -ge 3 ]]; then
    trap 'rm -f -- "$script"' EXIT
  fi
  runInstallation "$script"
  status=$?
  if (( status == 0 )) && [[ -n $JEEDOM_PACKAGE_PROGRESS ]]; then
    echo "100 finish" > "$JEEDOM_PACKAGE_PROGRESS"
  elif (( status == 75 )) && [[ $mode == background ]]; then
    echo "APT occupé après 10 minutes d’attente cumulée. Relancez l’installation plus tard." >&2
  fi
  exit "$status"
)

lockHeld() {
  lslocks -nru -o PATH | grep -Eq "^($1)$"
}

waitForLock() {
  local locks=$1 delay=1 now deadline step
  # Conserver le pourcentage et rétablir l'étape dès que le verrou est libre.
  if [[ -n ${JEEDOM_PACKAGE_PROGRESS:-} ]] && read -r step < "$JEEDOM_PACKAGE_PROGRESS"; then
    echo "${step%% *} apt-wait" > "$JEEDOM_PACKAGE_PROGRESS"
  fi
  now=$(uptimeCs) || exit 75
  deadline=$((now + remainingCs))
  echo "Attente d'un verrou APT/dpkg. Il reste $(((remainingCs + 99) / 100)) s." >&2
  while true; do
    if (( remainingCs < 100 )); then
      printf -v delay '0.%02d' "$remainingCs"
    fi
    sleep "$delay"
    now=$(uptimeCs) || exit 75
    remainingCs=$((deadline - now))
    (( remainingCs > 0 )) || exit 75
    lockHeld "$locks" || break
  done
  if [[ -n $step ]]; then
    echo "$step" > "$JEEDOM_PACKAGE_PROGRESS"
  fi
  if [[ -n $budget ]]; then
    echo "$remainingCs" > "$budget" || exit 75
  fi
}

runAptGet() {
  local errors status locks="$dpkgLocks|$archiveLock"
  if [[ $1 == update ]]; then
    locks=$listLock
  fi
  # APT renvoie aussi 100 pour les erreurs de dépôt. Ne rejouer que les conflits de verrou.
  # Le descripteur 3 laisse passer la sortie standard pendant la lecture des erreurs.
  while true; do
    errors=$(LC_ALL=C apt-get -o DPkg::Lock::Timeout=0 "$@" 2>&1 >&3)
    status=$?
    if (( status == 100 )) && grep -Eq "$lockError" <<< "$errors"; then
      waitForLock "$locks"
      continue
    fi
    [[ -z $errors ]] || printf '%s\n' "$errors" >&2
    return "$status"
  done 3>&1
}

# Le lanceur crée le compteur une fois. Les commandes suivantes le reçoivent
# en premier argument, car sudo filtre les variables d'environnement.
case "$1" in
  busy)       lockHeld "$dpkgLocks|$archiveLock|$listLock|$daily"; exit $? ;;
  # Le descripteur 3 appartient au lanceur, aucun démon ne doit en hériter.
  run)        shift; runInstallation "$@" 3<&-; exit $? ;;
  run-temporary|background) runPackage "$@" 3<&-; exit $? ;;
esac

budget=$1
shift
if [[ -n $budget ]]; then
  [[ $budget =~ ^/run/jeedom-apt\.[a-zA-Z0-9]{8}$ && -f $budget ]] || exit 75
  read -r remainingCs < "$budget" || exit 75
  [[ $remainingCs =~ ^[0-9]+$ ]] || exit 75
fi

case "$1" in
  node)
    JEEDOM_APT_BUDGET="$budget" exec /bin/bash "$(dirname "$0")/install_nodejs.sh"
    ;;
  configure)
    if lockHeld "$dpkgLocks"; then
      waitForLock "$dpkgLocks"
    fi
    exec dpkg --configure -a --force-confdef
    ;;
  *)
    runAptGet "$@"
    ;;
esac
