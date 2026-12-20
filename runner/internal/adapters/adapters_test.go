package adapters

import (
	"strings"
	"testing"
)

func TestRoundProblem(t *testing.T) {
	for _, c := range []struct{ cli, version, goos, want string }{
		{"claude", "2.1.332", "darwin", ""},
		{"claude", "2.2.0", "darwin", ""},
		{"claude", "10.0.0", "darwin", ""},
		{"codex", "0.179.0", "darwin", ""},
		{"codex", "0.180.0-alpha.1", "darwin", ""},
		{"claude", "2.1.331", "darwin", "claude 2.1.331 is older than 2.1.332"},
		{"codex", "0.174.0", "darwin", "codex 0.174.0 is older than 0.179.0"},
		{"codex", "", "darwin", "the version of codex is unknown"},
		{"claude", "2.1.332", "linux", "macOS only, not yet on linux"},
		{"gemini", "1.0.0", "darwin", "no sandbox of gemini"},
	} {
		got := RoundProblem(c.cli, c.version, c.goos)
		if (c.want == "") != (got == "") || !strings.Contains(got, c.want) {
			t.Errorf("%s %s on %s: %q, want %q", c.cli, c.version, c.goos, got, c.want)
		}
	}
}
