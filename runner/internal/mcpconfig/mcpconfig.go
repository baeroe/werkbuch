// Package mcpconfig writes the private files of one run: the MCP configuration (spec 8.1): the server `werkbuch-run`
// (`<APP_URL>/mcp`, bearer the run token) and the servers of the organization switched on in the project (spec
// MCP-Server 6), and the system prompt in a private temporary folder (0700, the file 0600), removed when the run ends.
// The CLI loads it in addition to the servers of the machine.
package mcpconfig

import (
	"encoding/json"
	"errors"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"syscall"

	"github.com/baeroe/werkbuch/runner/internal/protocol"
)

// File is the configuration of one run.
type File struct {
	Dir  string
	Path string
	// Servers are the names of the servers of the organization in the file (spec MCP-Server 6).
	Servers []string
	// Local is how many of them the CLI starts itself (`command`).
	Local int
	// Missing are the local servers left out because their command is not in the PATH, one line each for the log.
	Missing []string
	// Entries are the same servers for a CLI that takes them on its command line (Codex), the values never there.
	Entries []Entry
}

// Entry is one server of the organization as written to the file: a URL with headers, or the runner itself as the
// command (`mcp-start <folder> <command> <args…>`) with the variables of the server.
type Entry struct {
	Name    string
	URL     string
	Headers []protocol.NameValue
	Command string
	Args    []string
	Env     []protocol.NameValue
}

// Folder creates a private folder of the run (0700) without a file: the token of git lives in one of its own, out of
// the folder a light run may read (A531).
func Folder() (*File, error) {
	dir, err := os.MkdirTemp("", "werkbuch-run-")
	if err != nil {
		return nil, err
	}
	if err := os.Chmod(dir, 0o700); err != nil {
		os.RemoveAll(dir)
		return nil, err
	}
	return &File{Dir: dir}, nil
}

// Write creates the folder and the file for the run. A local server starts in the folder start (the worktree of a
// code run, an empty folder else: the `.npmrc` or `node_modules` of a pull request must not choose the code that runs
// with the key): Claude Code starts it in its own working folder and has no `cwd`, so the runner itself starts it
// (`werkbuch-runner mcp-start <folder> <command> <args…>`, see Launch).
func Write(run protocol.Run, start string) (*File, error) {
	f, err := Folder()
	if err != nil {
		return nil, err
	}
	dir := f.Dir
	name := run.Werkbuch.ServerName
	if name == "" {
		name = "werkbuch-run"
	}
	servers := map[string]any{name: map[string]any{
		"type":    "http",
		"url":     run.Werkbuch.MCPURL,
		"headers": map[string]string{"Authorization": "Bearer " + run.Werkbuch.Token},
	}}
	self, err := os.Executable()
	if err != nil {
		os.RemoveAll(dir)
		return nil, err
	}
	var names, missing []string
	var entries []Entry
	local := 0
	for _, s := range run.MCPServers {
		if s.Name == name {
			continue
		}
		switch {
		case s.Kind == "http" && s.URL != nil:
			headers := map[string]string{}
			for _, h := range s.Headers {
				headers[h.Name] = h.Value
			}
			servers[s.Name] = map[string]any{"type": "http", "url": *s.URL, "headers": headers}
			entries = append(entries, Entry{Name: s.Name, URL: *s.URL, Headers: s.Headers})
		case s.Kind == "local" && s.Command != nil:
			command, err := lookPath(*s.Command, start)
			if err != nil {
				missing = append(missing, "MCP server "+s.Name+": the command "+*s.Command+" is not in the PATH of the runner; the run goes on without it")
				continue
			}
			env := map[string]string{}
			for _, v := range s.Env {
				env[v.Name] = v.Value
			}
			args := append([]string{"mcp-start", start, command}, s.Args...)
			servers[s.Name] = map[string]any{"type": "stdio", "command": self, "args": args, "env": env}
			entries = append(entries, Entry{Name: s.Name, Command: self, Args: args, Env: s.Env})
			local++
		default:
			continue
		}
		names = append(names, s.Name)
	}
	data, _ := json.MarshalIndent(map[string]any{"mcpServers": servers}, "", "  ")
	path := filepath.Join(dir, "mcp.json")
	if err := os.WriteFile(path, data, 0o600); err != nil {
		os.RemoveAll(dir)
		return nil, err
	}
	return &File{Dir: dir, Path: path, Servers: names, Local: local, Missing: missing, Entries: entries}, nil
}

// lookPath finds a command in the PATH of the runner; a relative path (`bin/server`) counts from the start folder, so
// in an empty folder it finds nothing.
func lookPath(command, start string) (string, error) {
	if strings.Contains(command, "/") && !filepath.IsAbs(command) {
		command = filepath.Join(start, command)
	}
	return exec.LookPath(command)
}

// PrefixEnv names the prefix of the variables of a server that Codex hands on under other names (WERKBUCH_MCP_<n>_<name>):
// Launch gives them back their names, so two servers may share a name and none of them changes the variables of Codex.
const PrefixEnv = "WERKBUCH_MCP_PREFIX"

// Launch is `werkbuch-runner mcp-start <folder> <command> <args…>`: it changes into the folder and becomes the
// command (exec, the CLI keeps talking to the same process), with the environment the CLI gave it.
func Launch(args []string) error {
	if len(args) < 2 {
		return errors.New("mcp-start needs a folder and a command")
	}
	if err := os.Chdir(args[0]); err != nil {
		return err
	}
	return syscall.Exec(args[1], args[1:], Environ(os.Environ()))
}

// Environ is the environment of a local server: with PrefixEnv set, a variable under that prefix gets its own name back.
func Environ(env []string) []string {
	prefix := ""
	for _, kv := range env {
		if v, ok := strings.CutPrefix(kv, PrefixEnv+"="); ok {
			prefix = v
		}
	}
	if prefix == "" {
		return env
	}
	// a variable of the server replaces one of the same name Codex hands on (PATH, HOME)
	own := map[string]bool{}
	for _, kv := range env {
		if rest, ok := strings.CutPrefix(kv, prefix); ok {
			own[strings.SplitN(rest, "=", 2)[0]] = true
		}
	}
	out := make([]string, 0, len(env))
	for _, kv := range env {
		rest, ok := strings.CutPrefix(kv, prefix)
		if !ok && (strings.HasPrefix(kv, PrefixEnv+"=") || own[strings.SplitN(kv, "=", 2)[0]]) {
			continue
		}
		out = append(out, rest)
	}
	return out
}

// Put writes another private file of the run into the folder (0600), like the system prompt.
func (f *File) Put(name, content string) (string, error) {
	path := filepath.Join(f.Dir, name)
	return path, os.WriteFile(path, []byte(content), 0o600)
}

// Remove deletes folder and file.
func (f *File) Remove() {
	if f != nil {
		os.RemoveAll(f.Dir)
	}
}
