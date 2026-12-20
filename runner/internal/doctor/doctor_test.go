package doctor

import (
	"context"
	"errors"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"strings"
	"testing"

	"github.com/baeroe/werkbuch/runner/internal/config"
	"github.com/baeroe/werkbuch/runner/internal/fakewerkbuch"
	"github.com/baeroe/werkbuch/runner/internal/keyring"
	"github.com/baeroe/werkbuch/runner/internal/protocol"
)

func find(checks []Check, name string) Check {
	for _, c := range checks {
		if c.Name == name {
			return c
		}
	}
	return Check{}
}

func TestChecks(t *testing.T) {
	keyring.Mock()
	fake := fakewerkbuch.New()
	defer fake.Close()
	up := http.NewServeMux()
	up.HandleFunc("/up", func(w http.ResponseWriter, r *http.Request) {})
	up.Handle("/", fake.Config.Handler)
	fake.Config.Handler = up

	dir := t.TempDir()
	env := Env{ConfigFile: filepath.Join(dir, "config.yaml"), DataDir: filepath.Join(dir, "data"), Socket: filepath.Join(dir, "none.sock"), Version: "1.0.0", ClaudeDir: dir,
		Run: func(ctx context.Context, name string, args ...string) ([]byte, error) {
			switch {
			case name == "git":
				return []byte("git version 2.50.0\n"), nil
			case name == "claude" && args[0] == "mcp":
				return []byte("werkbuch: " + fake.URL + "/mcp (HTTP) - ✔ Connected\n"), nil
			}
			return nil, errors.New("nope")
		}}

	if checks := Checks(context.Background(), env); !Failed(checks) || find(checks, "config").Level != Fail {
		t.Fatalf("no config: %+v", checks)
	}
	config.Save(env.ConfigFile, config.Config{Instance: fake.URL})
	checks := Checks(context.Background(), env)
	if find(checks, "keychain").Level != Fail {
		t.Fatalf("no token: %+v", checks)
	}
	keyring.Set(fake.URL, fakewerkbuch.Token)
	checks = Checks(context.Background(), env)
	for name, level := range map[string]string{"config": OK, "keychain": OK, "instance": OK, "token": OK, "git": OK, "data": OK, "daemon": Warn, "agents": Fail, "werkbuch access": Warn} {
		if c := find(checks, name); c.Level != level {
			t.Errorf("%s: %+v", name, c)
		}
	}
	if !strings.Contains(find(checks, "werkbuch access").Detail, "werkbuch reaches") && !strings.Contains(find(checks, "werkbuch access").Detail, "MCP server werkbuch") {
		t.Errorf("%+v", find(checks, "werkbuch access"))
	}
	keyring.Set(fake.URL, "wbr_revokedrevokedrevokedrevoked")
	if c := find(Checks(context.Background(), env), "token"); c.Level != Fail || !strings.Contains(c.Detail, "revoked") || strings.Contains(c.Detail, "wbr_") {
		t.Fatalf("%+v", c)
	}
}

func TestChecksNameTheCheckoutsOfTheRounds(t *testing.T) {
	dir := t.TempDir()
	env := Env{ConfigFile: filepath.Join(dir, "config.yaml"), DataDir: filepath.Join(dir, "data"), Socket: filepath.Join(dir, "none.sock"), ClaudeDir: dir,
		Run: func(context.Context, string, ...string) ([]byte, error) { return nil, errors.New("nope") }}
	config.Save(env.ConfigFile, config.Config{Instance: "http://127.0.0.1:1"})
	if c := find(Checks(context.Background(), env), "checkouts"); c.Level != OK || !strings.Contains(c.Detail, "no round") {
		t.Fatalf("%+v", c)
	}
	web := filepath.Join(env.DataDir, "checkouts", "WEB")
	for _, args := range [][]string{{"init", "--quiet", "-b", "main", web}, {"-C", web, "commit", "--quiet", "--allow-empty", "-m", "first"}} {
		cmd := exec.Command("git", args...)
		cmd.Env = append(os.Environ(), "GIT_CONFIG_GLOBAL=/dev/null", "GIT_AUTHOR_NAME=t", "GIT_AUTHOR_EMAIL=t@example.com", "GIT_COMMITTER_NAME=t", "GIT_COMMITTER_EMAIL=t@example.com")
		if out, err := cmd.CombinedOutput(); err != nil {
			t.Fatalf("%v %s", err, out)
		}
	}
	c := find(Checks(context.Background(), env), "checkouts")
	if c.Level != OK || !regexp.MustCompile(`^1 for the rounds of the manager in .+/checkouts: WEB at [0-9a-f]{7,} \(fetched 20`).MatchString(c.Detail) {
		t.Fatalf("%+v", c)
	}
}

func TestSandboxOfTheRounds(t *testing.T) {
	dir := t.TempDir()
	cli := func(name, version string) protocol.CLI {
		return protocol.CLI{CLI: name, Installed: true, Version: &version}
	}
	checked := []protocol.CLI{cli("claude", "2.1.332"), cli("codex", "0.180.1"), {CLI: "codex"}}
	if level, detail := sandbox("darwin", checked, dir); level != OK {
		t.Fatalf("%s %s", level, detail)
	}
	if level, detail := sandbox("linux", checked, dir); level != Warn || !strings.Contains(detail, "no round of the manager starts here") || !strings.Contains(detail, "macOS only") {
		t.Fatalf("%s %s", level, detail)
	}
	if level, detail := sandbox("darwin", []protocol.CLI{cli("claude", "2.1.331")}, dir); level != Warn || !strings.Contains(detail, "claude 2.1.331 is older than 2.1.332") {
		t.Fatalf("%s %s", level, detail)
	}
	os.WriteFile(filepath.Join(dir, "settings.json"), []byte(`{"sandbox":{"excludedCommands":["docker *"]}}`), 0o600)
	if level, detail := sandbox("darwin", checked, dir); level != Warn || !strings.Contains(detail, "widen") {
		t.Fatalf("%s %s", level, detail)
	}
}

func TestToolsOfTheRounds(t *testing.T) {
	home, _ := os.UserHomeDir()
	bin := t.TempDir()
	binary, shim := filepath.Join(bin, "rg"), filepath.Join(bin, "rg-shim")
	os.WriteFile(binary, []byte("\xcf\xfa\xed\xfe"), 0o755)
	os.WriteFile(shim, []byte("#!/bin/sh\nexec mise x -- rg"), 0o755)
	at := func(paths map[string]string) func(string) (string, error) {
		return func(tool string) (string, error) {
			if p, ok := paths[tool]; ok {
				return p, nil
			}
			return "", exec.ErrNotFound
		}
	}
	if level, detail := roundTools(at(map[string]string{"git": "/usr/bin/git", "rg": binary})); level != OK || !strings.Contains(detail, "/usr/bin/git and ") {
		t.Fatalf("%s %s", level, detail)
	}
	if level, detail := roundTools(at(map[string]string{"git": "/usr/bin/git"})); level != Warn || !strings.Contains(detail, "rg is not installed") {
		t.Fatalf("%s %s", level, detail)
	}
	// t.TempDir lies in the temporary folder, which the shell of a round cannot read either
	if level, detail := roundTools(at(map[string]string{"git": "/usr/bin/git", "rg": shim})); level != Warn || !strings.Contains(detail, "rg is a script") {
		t.Fatalf("%s %s (home %s)", level, detail, home)
	}
}
