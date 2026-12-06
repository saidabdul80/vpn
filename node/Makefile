VERSION ?= $(shell git -C .. describe --tags --always --dirty 2>/dev/null || echo dev)
GO ?= $(shell command -v go || echo ../.tools/go/bin/go)
LDFLAGS := -s -w -X main.version=$(VERSION)

.PHONY: build test e2e lint
build:
	@mkdir -p bin
	for c in ashlab-agent ashlab-proxy ashlab-labcp; do CGO_ENABLED=0 GOOS=linux GOARCH=amd64 $(GO) build -trimpath -ldflags "$(LDFLAGS)" -o bin/$$c ./cmd/$$c || exit 1; done

test:
	$(GO) vet ./...
	$(GO) test -race -count=1 ./...

e2e: build
	sudo ../tests/e2e/netns-lab.sh
