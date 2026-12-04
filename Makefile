# SPDX-FileCopyrightText: 2026 Leon Namowitz
# SPDX-License-Identifier: MIT
#
# Shortcuts for the shell scripts (which also work without make):
#   make version              show the current version
#   make version v0.3.2       set it everywhere      (= sh bump-version.sh 0.3.2; V=0.3.2 works too)
#   make build                build and package      (= sh build.sh)
#   make release              tag v<version> and push it; GitHub builds and publishes the release

# "make version v0.3.2": take the word after "version" as the version and
# give it an empty rule, so make does not try to build a target called v0.3.2
ifeq (version,$(firstword $(MAKECMDGOALS)))
  V ?= $(word 2,$(MAKECMDGOALS))
  $(eval $(wordlist 2,$(words $(MAKECMDGOALS)),$(MAKECMDGOALS)):;@:)
endif

.PHONY: version build release

version:
	@sh bump-version.sh $(V)

build:
	sh build.sh

release:
	@v=$$(sh bump-version.sh); \
	if [ -n "$$(git status --porcelain)" ]; then echo "commit your changes first"; exit 1; fi; \
	git tag "v$$v" && git push && git push origin "v$$v"
