#!/bin/bash
mkdir -p /work/corpus /work/zips /work/pages && cd /work
for p in $(seq 1 10); do curl -s -A "composer-corpus/1.0" "https://packagist.org/explore/popular.json?per_page=100&page=$p" -o pages/$p.json & done; wait
php -r 'foreach (glob("pages/*.json") as $f) foreach (json_decode(file_get_contents($f),true)["packages"] ?? [] as $x) echo $x["name"],"\n";' | sort -u > names.txt
cat > one.sh <<'E2'
n=$1; o=${n/\//__}
u=$(curl -s -m 20 "https://repo.packagist.org/p2/$n.json" | php -r '$d=json_decode(stream_get_contents(STDIN),true); $v=$d["packages"][$argv[1]][0]["dist"]["url"]??""; echo preg_replace("#^https://api.github.com/repos/([^/]+/[^/]+)/zipball/#","https://codeload.github.com/$1/legacy.zip/",$v);' "$n")
[ -n "$u" ] && curl -sL -m 60 "$u" -o "/work/zips/$o.zip" && mkdir -p "/work/corpus/$o" && unzip -qq -o "/work/zips/$o.zip" '*.php' -d "/work/corpus/$o" 2>/dev/null
rm -f "/work/zips/$o.zip"
E2
xargs -P 16 -n 1 bash one.sh < names.txt
echo "names=$(wc -l < names.txt) dirs=$(ls corpus | wc -l) files=$(find corpus -name '*.php' | wc -l)" > /work/fetch.done
# Then: install nikic/php-parser in /work/parser and run
#   for i in $(seq 0 11); do php scan.php $i 12 > /work/out.$i & done; wait; php dedup.php
grep -rlE --include=*.php "catch *\(" corpus | sed "s#^#/work/#" > files.txt
