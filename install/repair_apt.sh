#!/bin/bash
# Dépannage manuel en terminal ou depuis la configuration de Jeedom.
set -euo pipefail

abort() {
    echo "$2" >&2
    exit "$1"
}

# Plusieurs verrous du même processus sont normaux. Refuser toute ambiguïté,
# notamment quand dpkg a pris le relais pour installer un paquet.
apt_holder() {
    LC_ALL=C lslocks -nru -o PID,MODE,PATH | awk '
        BEGIN {
            locks["/var/lib/dpkg/lock"] = 1
            locks["/var/lib/dpkg/lock-frontend"] = 1
            locks["/var/lib/apt/lists/lock"] = 1
            locks["/var/cache/apt/archives/lock"] = 1
            locks["/run/unattended-upgrades.lock"] = 1
            locks["/var/run/unattended-upgrades.lock"] = 1
        }
        $2 == "WRITE" && ($3 in locks) {
            if ($1 <= 1 || (pid && pid != $1)) exit 1
            pid = $1
        }
        END { print pid + 0 }'
}

inspect() {
    local exe args start
    if pgrep -x dpkg >/dev/null; then
        abort 10 "dpkg est en cours d'exécution. Réessayer plus tard."
    fi
    pid=$(apt_holder) || abort 10 "Plusieurs opérations en cours ou verrous illisibles."
    if (( pid == 0 )); then
        flock -n 9 || abort 11 "Verrou quotidien occupé sans processus APT identifiable."
        process=idle
        target=idle:0:0
        return
    fi

    # Les noms courts de l'outil de mise à jour et de son assistant d'arrêt
    # sont identiques. Vérifier le véritable script exécuté par Python.
    start=$(awk '{print $22}' "/proc/$pid/stat") || abort 13 "Processus terminé."
    exe=$(readlink "/proc/$pid/exe") || abort 13 "Processus terminé."
    case "$exe" in
        /usr/bin/apt|/usr/bin/apt-get) process=${exe##*/} ;;
        /usr/bin/python3*)
            mapfile -d '' -n 2 -t args < "/proc/$pid/cmdline"
            case "${args[1]:-}" in
                /usr/bin/unattended-upgrade|/usr/bin/unattended-upgrades) process=unattended-upgrade ;;
                *) abort 10 "Processus Python non reconnu." ;;
            esac
            ;;
        *) abort 10 "dpkg actif ou processus non pris en charge." ;;
    esac
    target="$process:$pid:$start"
}

repair() {
    local expected=$1 deadline
    # Revérifier les verrous et l'heure de démarrage, même si le PID est identique.
    inspect
    [[ $target == "$expected" ]] || abort 13 "La situation a changé. Relancer le diagnostic."
    if (( pid != 0 )); then
        echo "Demande d'arrêt de $process (PID $pid)."
        kill -TERM "$pid" || abort 1 "Impossible de demander l'arrêt du processus."
        deadline=$((SECONDS + 30))
        while kill -0 "$pid" 2>/dev/null; do
            (( SECONDS < deadline )) || abort 1 "Le processus est toujours actif. Aucun arrêt forcé."
            sleep 1
        done
    fi

    # apt.systemd.daily peut conserver son verrou le temps que son fils s'arrête.
    flock -w 30 9 || abort 11 "Verrou quotidien toujours occupé. Réessayer plus tard."
    pid=$(apt_holder) || abort 10 "Plusieurs opérations en cours ou verrous illisibles."
    (( pid == 0 )) || abort 10 "Une autre opération a démarré. Réessayer plus tard."
    echo "Configuration des paquets en attente…"
    if [[ $mode != terminal ]]; then
        DEBIAN_FRONTEND=noninteractive dpkg --force-confdef --force-confold --configure -a 8>&- 9>&- ||
            abort 1 "Échec de la configuration des paquets. Consulter les erreurs ci-dessus."
    else
        dpkg --configure -a 8>&- 9>&-
    fi
    echo "Déblocage terminé. Vous pouvez relancer l'installation des dépendances."
}

(( EUID == 0 )) || abort 1 "Exécuter cette commande en root."
mode=${1:-terminal}
if [[ $mode == terminal && ! -t 0 ]]; then
    abort 1 "Exécuter cette commande depuis un terminal."
fi

exec 8>>/run/jeedom-apt-repair.lock
if [[ $mode == --run ]]; then
    # Le lanceur garde le verrou jusqu'à sa sortie.
    flock -w 30 8 || abort 12 "Un déblocage est déjà en cours."
else
    flock -n 8 || abort 12 "Un déblocage est déjà en cours."
fi
exec 9>>/var/lib/apt/daily_lock
case "$mode" in
    --check)
        inspect
        elapsed=0
        if (( pid != 0 )); then
            elapsed=$(ps -p "$pid" -o etimes=) || abort 13 "Processus terminé."
        fi
        echo "$target ${elapsed// /}"
        ;;
    --start)
        inspect
        [[ $target == "${2:-}" ]] || abort 13 "La situation a changé. Relancer le diagnostic."
        echo "[$(date '+%F %T')] Déblocage APT demandé depuis Jeedom."
        if [[ -d /run/systemd/system ]] && command -v systemd-run >/dev/null; then
            # Lancé depuis Apache, dpkg serait arrêté avec lui si un paquet redémarre le service.
            log=$(readlink -f /proc/$$/fd/1 || true)
            output=()
            if [[ -f $log ]]; then
                output=(--property="StandardOutput=append:$log" --property="StandardError=append:$log")
            fi
            systemd-run --quiet --no-block --collect --unit=jeedom-apt-repair "${output[@]}" \
                /bin/bash "$(readlink -f "$0")" --run "$target" ||
                abort 1 "Impossible de lancer le déblocage."
        else
            repair "$target" </dev/null &
        fi
        ;;
    --run)
        repair "${2:-}"
        ;;
    terminal)
        inspect
        if (( pid != 0 )); then
            ps -p "$pid" -o pid,etime,args
            read -r -p "Si cette commande est bloquée, saisir son PID pour demander son arrêt : " confirm
            [[ $confirm == "$pid" ]] || exit 1
        fi
        repair "$target"
        ;;
    *) abort 1 "Option inconnue." ;;
esac
