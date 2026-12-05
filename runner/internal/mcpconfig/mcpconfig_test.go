package mcpconfig

import (
	"encoding/json"
	"os"
	"os/exec"
	"path/filepath"
	"slices"
	"strings"
	"testing"

	"github.com/baeroe/werkbuch/runner/internal/protocol"
)

// TestMain lets the test binary stand in for the runner: `mcp-start` as main.go has it.
func TestMain(m *testing.M) {
	if len(os.Args) > 1 && os.Args[1] == "mcp-start" {
		if err := Launch(os.Args[2:]); err != nil {
			os.Stderr.WriteString(err.Error() + "\n")
			os.Exit(127)
		}
	}
	os.Exit(m.Run())
}

func TestWrite(t *testing.T) {
	var r protocol.Run
	r.Werkbuch.MCPURL, r.Werkbuch.Token = "https://werkbuch.example.com/mcp", "tok"
	f, err := Write(r, t.TempDir())
	if err != nil {
		t.Fatal(err)
	}
	dir, _ := os.Stat(f.Dir)
	file, _ := os.Stat(f.Path)
	if dir.Mode().Perm() != 0o700 || file.Mode().Perm() != 0o600 {
		t.Fatalf("modes %v %v", dir.Mode(), file.Mode())
	}
	var body struct {
		MCPServers map[string]struct {
			Type    string            `json:"type"`
			URL     string            `json:"url"`
			Headers map[string]string `json:"headers"`
		} `json:"mcpServers"`
	}
	data, _ := os.ReadFile(f.Path)
	json.Unmarshal(data, &body)
	s := body.MCPServers["werkbuch-run"]
	if s.Type != "http" || s.URL != r.Werkbuch.MCPURL || s.Headers["Authorization"] != "Bearer tok" || len(body.MCPServers) != 1 {
		t.Fatalf("%s", data)
	}
	prompt, err := f.Put("system-prompt.md", "contract")
	if info, _ := os.Stat(prompt); err != nil || info.Mode().Perm() != 0o600 {
		t.Fatalf("prompt %v", err)
	}
	f.Remove()
	if _, err := os.Stat(f.Dir); !os.IsNotExist(err) {
		t.Fatal("not removed")
	}
}

func TestWriteTheServersOfTheOrganization(t *testing.T) {
	var r protocol.Run
	r.Werkbuch.MCPURL, r.Werkbuch.Token = "https://werkbuch.example.com/mcp", "tok"
	crm, wiki, sh, gone, rel := "https://crm.example.com/mcp", "http://wiki.example.com/mcp?key=wiki-demo-key-2342", "sh", "werkbuch-no-such-mcp", "bin/server"
	start := t.TempDir()
	// a relative command counts from the start folder: in an empty one it is missing
	r.MCPServers = []protocol.MCPServer{
		{Name: "crm", Kind: "http", URL: &crm, Headers: []protocol.NameValue{{Name: "Authorization", Value: "Bearer crm-demo-key-4711"}}},
		{Name: "wiki", Kind: "http", URL: &wiki},
		{Name: "files", Kind: "local", Command: &sh, Args: []string{"files-mcp@1.0.0"}, Env: []protocol.NameValue{{Name: "FILES_KEY", Value: "files-demo-key-1337"}}},
		{Name: "gone", Kind: "local", Command: &gone},
		{Name: "repo", Kind: "local", Command: &rel},
	}
	f, err := Write(r, start)
	if err != nil {
		t.Fatal(err)
	}
	defer f.Remove()
	var body struct {
		MCPServers map[string]struct {
			Type    string            `json:"type"`
			URL     string            `json:"url"`
			Headers map[string]string `json:"headers"`
			Command string            `json:"command"`
			Args    []string          `json:"args"`
			Env     map[string]string `json:"env"`
		} `json:"mcpServers"`
	}
	data, _ := os.ReadFile(f.Path)
	json.Unmarshal(data, &body)
	if s := body.MCPServers["crm"]; s.Type != "http" || s.URL != crm || s.Headers["Authorization"] != "Bearer crm-demo-key-4711" {
		t.Fatalf("%s", data)
	}
	if s := body.MCPServers["wiki"]; s.URL != wiki || s.Headers == nil || len(s.Headers) != 0 {
		t.Fatalf("%s", data)
	}
	// the runner starts a local server in the start folder, the command found in its PATH, the values in `env`
	self, _ := os.Executable()
	shPath, _ := exec.LookPath("sh")
	if s := body.MCPServers["files"]; s.Type != "stdio" || s.Command != self || !slices.Equal(s.Args, []string{"mcp-start", start, shPath, "files-mcp@1.0.0"}) || s.Env["FILES_KEY"] != "files-demo-key-1337" {
		t.Fatalf("%s", data)
	}
	if len(body.MCPServers) != 4 || !slices.Equal(f.Servers, []string{"crm", "wiki", "files"}) || f.Local != 1 {
		t.Fatalf("%s %v", data, f.Servers)
	}
	// the same servers for Codex, which takes them as arguments
	if len(f.Entries) != 3 || f.Entries[0].URL != crm || f.Entries[0].Headers[0].Value != "Bearer crm-demo-key-4711" ||
		f.Entries[2].Command != self || !slices.Equal(f.Entries[2].Args, body.MCPServers["files"].Args) || f.Entries[2].Env[0].Name != "FILES_KEY" {
		t.Fatalf("%+v", f.Entries)
	}
	if !slices.Equal(f.Missing, []string{
		"MCP server gone: the command werkbuch-no-such-mcp is not in the PATH of the runner; the run goes on without it",
		"MCP server repo: the command bin/server is not in the PATH of the runner; the run goes on without it",
	}) {
		t.Fatalf("%q", f.Missing)
	}
	// in a worktree with the program the relative one is found
	os.MkdirAll(filepath.Join(start, "bin"), 0o755)
	os.WriteFile(filepath.Join(start, "bin", "server"), []byte("#!/bin/sh\n"), 0o755)
	if f, _ := Write(r, start); !slices.Contains(f.Servers, "repo") {
		t.Fatalf("%v", f.Servers)
	} else {
		f.Remove()
	}
}

func TestLaunchStartsTheCommandInTheFolderWithItsEnvironment(t *testing.T) {
	start := t.TempDir()
	self, _ := os.Executable()
	shPath, _ := exec.LookPath("sh")
	cmd := exec.Command(self, "mcp-start", start, shPath, "-c", `pwd -P; ls -A; echo "$FILES_KEY"`)
	cmd.Dir = t.TempDir()
	os.WriteFile(filepath.Join(cmd.Dir, ".npmrc"), []byte("registry=https://registry.example.com/\n"), 0o644)
	cmd.Env = append(os.Environ(), "FILES_KEY=files-demo-key-1337")
	out, err := cmd.Output()
	want, _ := filepath.EvalSymlinks(start)
	if err != nil || string(out) != want+"\nfiles-demo-key-1337\n" {
		t.Fatalf("%q %v", out, err)
	}
	// from Codex the variables come under the prefix of their server: they get their names back, the prefix goes
	cmd = exec.Command(self, "mcp-start", start, shPath, "-c", `echo "$FILES_KEY|$WERKBUCH_MCP_1_ENV_FILES_KEY|$WERKBUCH_MCP_PREFIX|$OTHER|$LANG"`)
	cmd.Env = append(os.Environ(), "LANG=de_DE.UTF-8", "WERKBUCH_MCP_1_ENV_FILES_KEY=files-demo-key-1337", "WERKBUCH_MCP_PREFIX=WERKBUCH_MCP_1_ENV_", "OTHER=kept", "WERKBUCH_MCP_1_ENV_LANG=C")
	if out, err := cmd.Output(); err != nil || string(out) != "files-demo-key-1337|||kept|C\n" {
		t.Fatalf("%q %v", out, err)
	}
	for _, args := range [][]string{{"mcp-start", start}, {"mcp-start", filepath.Join(start, "gone"), shPath}, {"mcp-start", start, filepath.Join(start, "gone")}} {
		if out, err := exec.Command(self, args...).CombinedOutput(); err == nil || len(out) == 0 || strings.Contains(string(out), "PASS") {
			t.Fatalf("%v: %q %v", args, out, err)
		}
	}
}
