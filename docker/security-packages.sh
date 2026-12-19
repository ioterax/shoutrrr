#!/bin/sh
set -eu

# These are the stable aports revisions for the two pinned base images.
# Use the distribution packages directly once the native index catches up.
case "$(cat /etc/alpine-release)" in
    3.25.*)
        revision=4d62dac8d4f41291a4424ce7bc29773a53d72336
        checksum=b8ca50e5710ec01a9fa0086fc61bce0c2893ee9b02f3466d515a29b63a5c55d9
        busybox_min=1.38.0-r13
        sqlite_min=3.54.1-r1
        ;;
    3.24.*)
        revision=6886ccb041fe43c9cf0f1a76ad3d9a1f2a24785c
        checksum=d8cef8fcaf10ce4c3f1138b020a4bd9de9ef8dc8adcefceff1f98f9edda28e65
        busybox_min=1.37.0-r35
        sqlite_min=
        ;;
    *) exit 1 ;;
esac

check_busybox() {
    apk info -e "busybox>=$busybox_min" "busybox-binsh>=$busybox_min" "ssl_client>=$busybox_min"
}

check_sqlite() {
    [ -z "$sqlite_min" ] || apk info -e "sqlite-libs>=$sqlite_min"
}

case "$1" in
    verify)
        check_busybox
        check_sqlite
        exit 0
        ;;
    install)
        if [ -d /fixes/main ]; then
            apk upgrade --no-network --no-cache --repositories-file /dev/null \
                --keys-dir /fixes/keys --repository /fixes/main
        fi
        check_busybox
        check_sqlite
        exit 0
        ;;
    build) ;;
    *) exit 64 ;;
esac

mkdir /fixes
packages=
check_busybox || packages=busybox
check_sqlite || packages="$packages sqlite"
[ -n "$packages" ] || exit 0
test "$(apk --print-arch)" = aarch64

# Build only the missing fixes as a regular user. abuild verifies the upstream
# sources against each pinned APKBUILD and signs the packages and local index.
# abuild resolves build dependencies from the cached distribution indexes.
apk add --update-cache alpine-sdk curl
curl -fsS --proto '=https' --retry 3 \
    "https://codeload.github.com/alpinelinux/aports/tar.gz/$revision" -o /tmp/aports.tar.gz
echo "$checksum  /tmp/aports.tar.gz" | sha256sum -c -
adduser -D -G abuild builder
mkdir /fixes/keys
chown builder /fixes /fixes/keys
cd /home/builder
for package in $packages; do
    tar -xzf /tmp/aports.tar.gz --strip-components=1 "aports-$revision/main/$package"
done
chown -R builder main

# The home directory, including the temporary signing key, is a tmpfs.
su - builder -c 'abuild-keygen -an && find "$HOME" -name "*.rsa.pub" -exec cp {} /fixes/keys/ \;'
cp /fixes/keys/*.rsa.pub /etc/apk/keys/
for package in $packages; do
    su - builder -c "cd main/$package && abuild -r -P /fixes"
done
