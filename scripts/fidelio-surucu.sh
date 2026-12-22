#!/usr/bin/env bash
# Fidelio bağlantı sürücüsü (docs/06 §6.6): Oracle'ın resmî JDBC thin sürücüsünü (ojdbc + orai18n) Maven Central'dan indirir, SHA-256'sını
# doğrular, sürücü klasörüne koyar ve JDBC köprüsünü (resources/fidelio/FidelioBridge.java) derler. pms kullanıcısıyla çalıştırılır;
# root gereken tek adım Java'dır:   dnf install -y java-17-openjdk-devel
#
#   bash scripts/fidelio-surucu.sh              ojdbc8 19.x + orai18n (varsayılan)
#   bash scripts/fidelio-surucu.sh --ojdbc6     yedek: ojdbc6 11.2.0.4 + orai18n 11.2.0.4 (canlıda denendi)
#   bash scripts/fidelio-surucu.sh --check      yalnız denetle (indirmez, derlemez)
#   bash scripts/fidelio-surucu.sh --derle      yalnız köprüyü yeniden derle (indirmez; kaynak değişmediyse ya da sürücü kurulu
#                                               değilse hiçbir şey yapmaz; scripts/guncelle.sh her güncellemede çağırır)
#   bash scripts/fidelio-surucu.sh --test-driver  testler için H2 JDBC sürücüsü de (yalnız geliştirme / CI)
#
# Sürücü klasörü: PMS_FIDELIO_DRIVER_DIR (.env) ya da storage/app/fidelio; proje klasörünün içinde olmalı. jar'lar depoya girmez.
# Sürüm ya da SHA değişirse app/Domain/Migration/Sync/Connection/BridgeRuntime.php JARS listesi de değişir (test ikisini karşılaştırır).
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
MAVEN="https://repo1.maven.org/maven2"

# ad|sürüm|maven yolu|sha256
OJDBC8="ojdbc8|19.33.0.0|com/oracle/database/jdbc/ojdbc8/19.33.0.0/ojdbc8-19.33.0.0.jar|1f15511f90948c560966c4b1d1e3f5628c20778a170ecd336e5937a3c295c205"
ORAI18N19="orai18n|19.33.0.0|com/oracle/database/nls/orai18n/19.33.0.0/orai18n-19.33.0.0.jar|df1dd69b92bb52d228b059aeb3dc148a1996a7ca2161c0a712d42de94f87dbee"
OJDBC6="ojdbc6|11.2.0.4|com/oracle/database/jdbc/ojdbc6/11.2.0.4/ojdbc6-11.2.0.4.jar|e70213917b5f0d7448072836da07c709930b89dd4b0cc14a1eef814836747900"
ORAI18N11="orai18n|11.2.0.4|com/oracle/database/nls/orai18n/11.2.0.4/orai18n-11.2.0.4.jar|0e3c0a0ceb08770e93466197c2da1a8ff9453616a0ed53f004050da541e4c785"
H2="h2|2.2.224|com/h2database/h2/2.2.224/h2-2.2.224.jar|b9d8f19358ada82a4f6eb5b174c6cfe320a375b5a9cb5a4fe456d623e6e55497"

say() { printf '%s\n' "$*"; }
die() { printf 'HATA: %s\n' "$*" >&2; exit 1; }

MODE=install
JARS=("$OJDBC8" "$ORAI18N19")
TEST=0
for arg in "$@"; do
    case "$arg" in
        --ojdbc6) JARS=("$OJDBC6" "$ORAI18N11") ;;
        --check) MODE=check ;;
        --derle) MODE=compile ;;
        --test-driver) TEST=1 ;;
        -h|--help) sed -n '2,16p' "$0"; exit 0 ;;
        *) die "bilinmeyen seçenek: $arg (--ojdbc6, --check, --derle, --test-driver)" ;;
    esac
done

if [ "$(id -u)" = "0" ] && [ "${FIDELIO_ALLOW_ROOT:-0}" != "1" ]; then
    die "root ile çalıştırmayın; uygulamanın kullanıcısıyla: sudo -u pms bash scripts/fidelio-surucu.sh"
fi

# Sürücü klasörü: .env'deki PMS_FIDELIO_DRIVER_DIR ya da storage/app/fidelio; proje dışına taşmaz
DIR="${PMS_FIDELIO_DRIVER_DIR:-}"
if [ -z "$DIR" ] && [ -f "$ROOT/.env" ]; then
    DIR="$(sed -n 's/^PMS_FIDELIO_DRIVER_DIR=//p' "$ROOT/.env" | tail -n1 | tr -d '"'"'"'')"
fi
DIR="${DIR:-$ROOT/storage/app/fidelio}"
case "$DIR" in /*) ;; *) DIR="$ROOT/$DIR" ;; esac
# --derle: sürücü hiç kurulmadıysa (Fidelio aktarımı kullanılmıyor) sessizce atlanır; klasör açılmaz
if [ "$MODE" = compile ] && ! ls "$DIR"/lib/ojdbc*.jar >/dev/null 2>&1; then
    say "Fidelio sürücüsü kurulu değil; köprü derlenmedi (gerekmiyor)."
    exit 0
fi
mkdir -p "$DIR"
DIR="$(cd "$DIR" && pwd -P)"
ROOT_REAL="$(cd "$ROOT" && pwd -P)"
case "$DIR/" in "$ROOT_REAL/"*) ;; *) die "sürücü klasörü proje klasörünün içinde olmalı" ;; esac

# Java 17+ (JDK: javac köprüyü derler)
JAVA="${PMS_JAVA_BINARY:-$(command -v java || true)}"
[ -n "$JAVA" ] && [ -x "$JAVA" ] || die "java yok. root ile: dnf install -y java-17-openjdk-devel"
JAVAC="$(dirname "$JAVA")/javac"
[ -x "$JAVAC" ] || JAVAC="$(command -v javac || true)"
MAJOR="$("$JAVA" -version 2>&1 | sed -n 's/.*version "\([0-9]*\).*/\1/p' | head -n1)"
[ -n "$MAJOR" ] && [ "$MAJOR" -ge 17 ] || die "Java ${MAJOR:-?} eski; 17 ya da üstü gerekli. root ile: dnf install -y java-17-openjdk-devel"
say "Java $MAJOR: tamam"

sha() { sha256sum "$1" | cut -d' ' -f1; }

fetch() {   # $1 = ad|sürüm|yol|sha, $2 = hedef klasör
    IFS='|' read -r name version path want <<<"$1"
    local file="$2/$(basename "$path")"
    if [ -f "$file" ] && [ "$(sha "$file")" = "$want" ]; then
        say "$name $version: zaten var, SHA-256 doğru"
        return
    fi
    [ "$MODE" = install ] || die "$name $version yok ya da SHA-256 tutmuyor"
    local tmp
    tmp="$(mktemp "$2/.indir.XXXXXX")"
    if command -v curl >/dev/null; then
        curl -fsSL --retry 3 -o "$tmp" "$MAVEN/$path" || { rm -f "$tmp"; die "$name indirilemedi ($MAVEN)"; }
    else
        wget -q -O "$tmp" "$MAVEN/$path" || { rm -f "$tmp"; die "$name indirilemedi ($MAVEN)"; }
    fi
    local got
    got="$(sha "$tmp")"
    if [ "$got" != "$want" ]; then
        rm -f "$tmp"
        die "$name $version SHA-256 tutmuyor (beklenen $want, gelen $got); dosya silindi"
    fi
    chmod 644 "$tmp"
    mv -f "$tmp" "$file"
    say "$name $version: indirildi, SHA-256 doğru"
}

mkdir -p "$DIR/lib"
# --check / --derle: kurulu takım denetlenir (yedek ojdbc6 kuruluysa onu); indirilmez
if [ "$MODE" != install ] && ls "$DIR"/lib/ojdbc6-*.jar >/dev/null 2>&1; then JARS=("$OJDBC6" "$ORAI18N11"); fi
for j in "${JARS[@]}"; do fetch "$j" "$DIR/lib"; done
# Tek sürücü takımı: seçilen indirilip doğrulandıktan sonra öbürü kaldırılır (indirme düşerse eski takım yerinde kalır)
if [ "$MODE" = install ]; then
    keep=()
    for j in "${JARS[@]}"; do IFS='|' read -r _ _ p _ <<<"$j"; keep+=("$(basename "$p")"); done
    for f in "$DIR"/lib/*.jar; do
        [ -e "$f" ] || continue
        b="$(basename "$f")"
        case " ${keep[*]} " in *" $b "*) ;; *) rm -f "$f"; say "kaldırıldı: $b" ;; esac
    done
fi
if [ "$TEST" = 1 ] && [ "$MODE" != compile ]; then
    mkdir -p "$DIR/test"
    fetch "$H2" "$DIR/test"
fi

# Köprü: depodaki kaynak derlenir; kaynağın SHA-256'sı yanına yazılır (ekran "kaynakla aynı sürüm mü" diye bakar)
SRC="$ROOT/resources/fidelio/FidelioBridge.java"
WANT_SRC="$(sha "$SRC")"
if [ "$MODE" = check ]; then
    [ -f "$DIR/bridge/FidelioBridge.class" ] || die "köprü derlenmemiş"
    [ "$(cat "$DIR/bridge/source.sha256" 2>/dev/null)" = "$WANT_SRC" ] || die "köprü eski: kaynak değişmiş, betiği yeniden çalıştırın"
    say "köprü: derlenmiş, kaynakla aynı"
elif [ "$MODE" = compile ] && [ -f "$DIR/bridge/FidelioBridge.class" ] && [ "$(cat "$DIR/bridge/source.sha256" 2>/dev/null)" = "$WANT_SRC" ]; then
    say "köprü: kaynakla aynı, yeniden derlenmedi"
    exit 0
else
    [ -n "$JAVAC" ] && [ -x "$JAVAC" ] || die "javac yok (JRE kurulu, JDK değil). root ile: dnf install -y java-17-openjdk-devel"
    BUILD="$(mktemp -d "$DIR/.derle.XXXXXX")"
    "$JAVAC" --release 11 -encoding UTF-8 -nowarn -d "$BUILD" "$SRC" 2>&1 | grep -v '^Picked up ' || true
    [ -f "$BUILD/FidelioBridge.class" ] || { rm -rf "$BUILD"; die "köprü derlenemedi"; }
    printf '%s\n' "$WANT_SRC" > "$BUILD/source.sha256"
    rm -rf "$DIR/bridge"
    mv "$BUILD" "$DIR/bridge"
    chmod 755 "$DIR/bridge"
    say "köprü: derlendi"
fi

# Deneme: köprü sürücüyü yükleyebiliyor mu (bağlanmaz)
CP="$DIR/bridge"
for f in "$DIR"/lib/*.jar; do CP="$CP:$f"; done
PROBE="$({ printf '{"op":"probe"}\n'; sleep 5; } | timeout 30 "$JAVA" -Duser.timezone=UTC -cp "$CP" FidelioBridge 2>/dev/null | head -n1 || true)"
case "$PROBE" in
    *'"driver":null'*|'') die "köprü sürücüyü yükleyemedi: $PROBE" ;;
    *'"orai18n":false'*) die "orai18n yüklenemedi (Türkçe karakter kümesi): $PROBE" ;;
esac
say "deneme: $PROBE"
say "Tamam. Ayarlar → Fidelio aktarımı → Bağlantı → Bağlantıyı dene; Geçiş Merkezi → Kurulacak bileşenler → Şimdi denetle."
