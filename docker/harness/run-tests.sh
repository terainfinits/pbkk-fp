#!/bin/sh
set -u

mkdir -p /tmp/project
cp -R /source/. /tmp/project/
cd /tmp/project

if [ -f tests.php ]; then
    timeout 85 php tests.php
elif [ -f tests.py ]; then
    timeout 85 python3 tests.py
elif find . -type f \( -name 'test_*.py' -o -name '*_test.py' \) -print -quit | grep -q .; then
    timeout 85 python3 -m pytest -q
else
    echo '__HARNESS_TESTS_SKIPPED__'
    exit 78
fi
