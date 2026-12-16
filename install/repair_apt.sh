#!/bin/bash
# Dépannage manuel avec sudo bash install/repair_apt.sh
set -euo pipefail

abort() {
    echo "$1" >&2
    exit 1
}

# Ne proposer que le processus APT qui détient effectivement un verrou.
# Ne jamais interrompre dpkg pendant la configuration des paquets.
apt_holder() {
    LC_ALL=C lslocks -nru -o PID,COMMAND,MODE,PATH | awk '
        BEGIN {
            locks["/var/lib/dpkg/lock"] = 1
            locks["/var/lib/dpkg/lock-frontend"] = 1
            locks["/var/lib/apt/lists/lock"] = 1
            locks["/var/cache/apt/archives/lock"] = 1
        }
        $3 == "WRITE" && ($4 in locks) {
            if ($1 <= 1 || ($2 != "apt" && $2 != "apt-get")) busy = 1
            if (pid && pid != $1) busy = 1
            pid = $1
        }
        END {
            if (busy) exit 1
            if (pid) print pid
        }'
}

stop_blocked_apt() {
    local pid=$1 confirm current deadline
    ps -p "$pid" -o pid,etime,args
    read -r -p "Si cette commande est bloquée, saisir son PID pour demander son arrêt : " confirm
    [[ $confirm == "$pid" ]] || exit 1
    current=$(apt_holder) || abort "Une autre opération est en cours."
    [[ $current == "$pid" ]] || abort "Le détenteur du verrou a changé."
    kill -TERM "$pid"
    deadline=$((SECONDS + 30))
    while kill -0 "$pid" 2>/dev/null; do
        (( SECONDS < deadline )) || abort "APT ne s'est pas arrêté. Vérifier le processus avant de réessayer."
        sleep 1
    done
}

if (( EUID != 0 )) || [[ ! -t 0 ]]; then
    abort "Exécuter cette commande en root depuis un terminal."
fi

exec 9>>/var/lib/apt/daily_lock
flock -n 9 || abort "Une mise à jour automatique ou une installation Jeedom est en cours."
pid=$(apt_holder) || abort "dpkg actif ou plusieurs opérations APT en cours. Réessayer plus tard."
if [[ -n $pid ]]; then
    stop_blocked_apt "$pid"
fi
dpkg --configure -a 9>&-
