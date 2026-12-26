#!/bin/sh
# SPDX-FileCopyrightText: 2026 Klaus Fischer
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# Downloads the validators for the e-invoice samples into a folder. CI keeps
# the folder between runs (cache key: this file), so a file is only fetched
# when its version changes here. A refused download is tried again, and every
# file has to match its checksum, whether it is new or from the cache.
#   build-tools/ci-validators.sh path/to/folder
set -eu

DIR="${1:?usage: $0 folder}"
mkdir -p "$DIR"

matches() {
	[ -f "$1" ] && echo "$2  $1" | sha256sum -c - >/dev/null 2>&1
}

# fetch <file name> <sha256> <url>
fetch() {
	if matches "$DIR/$1" "$2"; then
		echo "$1: from the cache"
		return
	fi
	for wait in 5 10 20 40 80 0; do
		if curl -fsSL --connect-timeout 20 --max-time 300 -o "$DIR/$1.part" "$3"; then
			if ! matches "$DIR/$1.part" "$2"; then
				echo "$1: the checksum does not match" >&2
				sha256sum "$DIR/$1.part" >&2
				rm -f "$DIR/$1.part"
				exit 1
			fi
			mv "$DIR/$1.part" "$DIR/$1"
			echo "$1: downloaded"
			return
		fi
		if [ "$wait" != 0 ]; then
			echo "$1: download failed, trying again in $wait s" >&2
			sleep "$wait"
		fi
	done
	echo "$1: could not be downloaded from $3" >&2
	exit 1
}

fetch mustang.jar 42d7868cb68264874a7b8cab4c3587b03b23ccc7cd72373da917f66758bb9736 \
	https://repo1.maven.org/maven2/org/mustangproject/Mustang-CLI/2.26.0/Mustang-CLI-2.26.0.jar
fetch kosit.jar 799e64befca97d4080e03608c80b85dd5a5ecc5f4ae4f35d1116ec2855b9a7c9 \
	https://github.com/itplr-kosit/validator/releases/download/v1.6.3/validator-1.6.3-standalone.jar
fetch kosit-xrechnung.zip 2530cd107c414511c5d0462ec10f886910395abfca820db82e83d70bf01221a8 \
	https://github.com/itplr-kosit/validator-configuration-xrechnung/releases/download/v2026-08-31/xrechnung-3.0.2-validator-configuration-2026-08-31.zip
fetch kosit-bis.zip 399395de5f6240a76ccc5751e4ee9dd329e37f5f7cfe4ee5c93188294ce8cd68 \
	https://github.com/itplr-kosit/validator-configuration-bis/releases/download/release-3.0.21/validation-configuration-bis-3.0.21.zip
