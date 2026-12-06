// Package blocklist matches hostnames against Threat Protection categories.
// Each category is a set of domains; a listed domain also blocks every
// subdomain of it. Lists are compiled by the control plane (one domain per
// line, lowercase) and downloaded by the agent.
package blocklist

import (
	"bufio"
	"io"
	"net"
	"os"
	"strings"
)

// MaxCategories is the number of categories one Set can hold.
const MaxCategories = 16

// Set is an immutable collection of category lists. Safe for concurrent reads.
type Set struct {
	cats    []string          // index = bit
	domains map[string]uint16 // domain -> category bitmask
}

// Empty returns a Set that blocks nothing.
func Empty() *Set { return &Set{domains: map[string]uint16{}} }

// Builder accumulates categories into a new Set.
type Builder struct{ s *Set }

// NewBuilder starts an empty set.
func NewBuilder() *Builder { return &Builder{s: Empty()} }

// AddFile adds the domains in path under category.
func (b *Builder) AddFile(category, path string) error {
	f, err := os.Open(path)
	if err != nil {
		return err
	}
	defer f.Close()
	return b.Add(category, f)
}

// Add adds one domain per line from r under category. Comments (#) and
// malformed lines are skipped.
func (b *Builder) Add(category string, r io.Reader) error {
	bit := -1
	for i, c := range b.s.cats {
		if c == category {
			bit = i
		}
	}
	if bit < 0 {
		if len(b.s.cats) >= MaxCategories {
			return nil
		}
		b.s.cats = append(b.s.cats, category)
		bit = len(b.s.cats) - 1
	}
	sc := bufio.NewScanner(r)
	sc.Buffer(make([]byte, 64*1024), 64*1024)
	for sc.Scan() {
		d := normalize(sc.Text())
		if d == "" || !strings.Contains(d, ".") {
			continue
		}
		b.s.domains[d] |= 1 << bit
	}
	return sc.Err()
}

// Build returns the finished set.
func (b *Builder) Build() *Set { return b.s }

// Categories returns the categories present in the set.
func (s *Set) Categories() []string { return append([]string(nil), s.cats...) }

// Len is the number of distinct domains.
func (s *Set) Len() int { return len(s.domains) }

// Mask returns the bitmask for the given categories (unknown ones are ignored).
func (s *Set) Mask(categories []string) uint16 {
	var m uint16
	for _, want := range categories {
		for i, c := range s.cats {
			if c == want {
				m |= 1 << i
			}
		}
	}
	return m
}

// Blocked reports whether host, or any parent domain of it, is listed in one
// of the categories in mask. IP literals are never blocked.
func (s *Set) Blocked(host string, mask uint16) bool {
	if mask == 0 || s == nil || len(s.domains) == 0 {
		return false
	}
	h := normalize(host)
	if h == "" || net.ParseIP(h) != nil {
		return false
	}
	for {
		if s.domains[h]&mask != 0 {
			return true
		}
		i := strings.IndexByte(h, '.')
		if i < 0 {
			return false
		}
		h = h[i+1:]
	}
}

func normalize(line string) string {
	if i := strings.IndexByte(line, '#'); i >= 0 {
		line = line[:i]
	}
	line = strings.TrimSpace(strings.ToLower(line))
	line = strings.TrimPrefix(line, "*.")
	line = strings.TrimSuffix(line, ".")
	if line == "" || len(line) > 253 || strings.ContainsAny(line, " \t/:@") {
		return ""
	}
	return line
}
