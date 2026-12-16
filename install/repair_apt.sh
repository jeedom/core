#!/bin/bash
# Dépannage manuel avec sudo bash install/repair_apt.sh
set -euo pipefail

if (( EUID != 0 )) || [[ ! -t 0 ]]; then
    echo "Exécuter cette commande en root depuis un terminal." >&2
    exit 1
fi

exec 9>>/var/lib/apt/daily_lock
flock -n 9 || { echo "Une mise à jour automatique ou une installation Jeedom est en cours." >&2; exit 1; }

# Ne proposer que le processus APT qui détient effectivement un verrou.
# Ne jamais interrompre dpkg pendant la configuration des paquets.
apt_holder() {
    LC_ALL=C lslocks -nru -o PID,COMMAND,MODE,PATH | awk '
        $3 == "WRITE" && ($4 == "/var/lib/dpkg/lock" || $4 == "/var/lib/dpkg/lock-frontend" ||
            $4 == "/var/lib/apt/lists/lock" || $4 == "/var/cache/apt/archives/lock") {
            if ($1 <= 1 || ($2 != "apt" && $2 != "apt-get") || (pid && pid != $1)) busy = 1
            pid = $1
        }
        END { if (busy) exit 1; if (pid) print pid }'
}

pid=$(apt_holder) || { echo "dpkg actif ou plusieurs opérations APT en cours. Réessayer plus tard." >&2; exit 1; }
if [[ -n $pid ]]; then
    ps -p "$pid" -o pid,etime,args
    read -r -p "Si cette commande est bloquée, saisir son PID pour demander son arrêt : " confirm
    [[ $confirm == "$pid" ]] || exit 1
    current=$(apt_holder) || exit 1
    [[ $current == "$pid" ]] || { echo "Le détenteur du verrou a changé." >&2; exit 1; }
    kill -TERM "$pid"
    for ((i=0; i<30; i++)); do
        kill -0 "$pid" 2>/dev/null || break
        sleep 1
    done
    if kill -0 "$pid" 2>/dev/null; then
        echo "APT ne s'est pas arrêté. Vérifier le processus avant de réessayer." >&2
        exit 1
    fi
fi
dpkg --configure -a 9>&-
