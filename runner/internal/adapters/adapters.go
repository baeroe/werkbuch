// Package adapters is the seam between a run and an agent CLI (spec 8.1): an adapter builds the call of its CLI and
// reads its output (stream-json, JSONL) into events of the log, the session, the usage and the answer.
package adapters

import (
	"context"
	"encoding/json"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"time"
	"unicode/utf8"

	"github.com/baeroe/werkbuch/runner/internal/mcpconfig"
	"github.com/baeroe/werkbuch/runner/internal/protocol"
)

// Job is what an adapter needs to start a run.
type Job struct {
	Run    protocol.Run
	Binary string // the path of the CLI
	Dir    string // the working folder (worktree or folder of the strand)
	// MCPConfig is the file with the server `werkbuch-run` (Claude Code); Codex takes the token from TokenEnv.
	MCPConfig string
	// SystemPromptFile holds the contract of the run (private, 0600), for CLIs that read it from a file.
	SystemPromptFile string
	// TokenEnv is the environment variable holding the run token for CLIs that read it from there (Codex only).
	TokenEnv string
	// Private is the private folder of the run (system prompt, prepared context); a light run may read it, so the MCP
	// config lives elsewhere (spec MCP-Server 6).
	Private string
	// MCPServers are the names of the servers of the organization in MCPConfig.
	MCPServers []string
	// MCPEntries are the same servers whole, for a CLI that takes them as arguments (Codex).
	MCPEntries []mcpconfig.Entry
}

// ReadRules are the allow rules of a light run (`review`, `comment`) in Claude Code (A493): reading files only in the
// worktree (`Read(./**)`, the working directory) and in the private folder of the run (an absolute rule `//…`, also
// under the path with symlinks resolved, `/var` is `/private/var` on macOS), and werkbuch through `werkbuch-run`. No
// bare `Read`, no shell (even `git log --output=<file>` writes). Grep and Glob have no path rules of their own: Claude
// Code checks them against the `Read` rules. What a light run would ask git for, the runner prepares (Job.Context).
// The servers of the organization come whole, writing tools too: their key limits them (spec MCP-Server 6).
func ReadRules(private string, servers []string) []string {
	rules := []string{"Read(./**)"}
	for _, d := range Paths(private) {
		rules = append(rules, "Read(/"+d+"/**)")
	}
	rules = append(rules, "mcp__werkbuch-run__*")
	for _, name := range servers {
		rules = append(rules, "mcp__"+name+"__*")
	}
	return rules
}

// Paths are the folders each as given and with symlinks resolved (`/var` is `/private/var` on macOS), without a
// trailing slash; an empty one is left out.
func Paths(dirs ...string) []string {
	var out []string
	for _, d := range dirs {
		if d = strings.TrimRight(d, "/"); d == "" {
			continue
		}
		out = append(out, d)
		if resolved, err := filepath.EvalSymlinks(d); err == nil && resolved != d {
			out = append(out, resolved)
		}
	}
	return out
}

// Hidden are the folders the shell of a round of the manager may not read (spec Klaus 8.2, WEBU-281): the home folder
// (logins of gh and git, keychains, the runner's config and data) and the temporary folder (the private folders of
// other runs with their tokens). Of them it reads only its checkouts and its own private folder (Paths of Dir and
// Private); it writes nothing and reaches no host. The CLI itself, outside that sandbox, still reaches the model and werkbuch.
func Hidden() []string {
	home, _ := os.UserHomeDir()
	return Paths(home, os.TempDir())
}

// RoundFloor is the oldest version of each CLI whose sandbox of a round was seen holding (WEBU-281, on macOS: Claude
// Code with `claude -p`, Codex with `codex exec`); an older one might pass over the settings without a word.
var RoundFloor = map[string]string{"claude": "2.1.332", "codex": "0.179.0"}

// RoundProblem says why a round of the manager may not start with this CLI of this version on this system ("" when it
// may): its shell would run without the sandbox it was seen holding in. Linux waits for that check (WEBU-283).
func RoundProblem(cli, version, goos string) string {
	floor, ok := RoundFloor[cli]
	switch {
	case !ok:
		return "the runner knows no sandbox of " + cli + " for a round"
	case goos != "darwin":
		return "the sandbox of a round is checked on macOS only, not yet on " + goos
	case version == "":
		return "the version of " + cli + " is unknown, a round needs " + floor + " or newer"
	case older(version, floor):
		return cli + " " + version + " is older than " + floor + ", the first whose sandbox of a round was checked: update it"
	}
	return ""
}

// older compares the numbers of two versions part by part; a part that is no number counts as 0.
func older(version, than string) bool {
	a, b := strings.Split(version, "."), strings.Split(than, ".")
	for i := range b {
		x, y := 0, number(b[i])
		if i < len(a) {
			x = number(a[i])
		}
		if x != y {
			return x < y
		}
	}
	return false
}

func number(part string) int {
	n := 0
	for _, r := range part {
		if r < '0' || r > '9' {
			break
		}
		n = n*10 + int(r-'0')
	}
	return n
}

// WriteTools are what a light run never gets.
var WriteTools = []string{"Bash", "Write", "Edit", "MultiEdit", "NotebookEdit"}

// Outcome is what the output of a run told.
type Outcome struct {
	SessionID string
	Usage     *protocol.Usage
	Answer    string // the last answer of the agent (summary, findings, reply)
	IsError   bool
	Error     string
	// Transient says the error may pass by itself (rate limit, overload, 5xx, no connection), RetryAfter when the usage
	// limit resets (nil unknown): werkbuch then tries again later (WEBU-96).
	Transient  bool
	RetryAfter *time.Time
	// Werkbuch lists MCP servers other than werkbuch-run that offered werkbuch's tools (A495).
	Werkbuch []string
}

// Stream reads the output of one run line by line.
type Stream interface {
	// Feed reads one line of standard output and returns the events it makes.
	Feed(line []byte) []protocol.Event
	// Outcome is what the lines told so far.
	Outcome() Outcome
	// Done tells the final result is in: the run ends there and later lines change nothing.
	Done() bool
}

// Adapter knows one CLI.
type Adapter interface {
	Name() string
	// Command builds the call; the prompt goes to its standard input.
	Command(job Job) *exec.Cmd
	// Stream starts reading the output of a run.
	Stream() Stream
}

// Steering is an adapter whose CLI takes further messages while it runs (WEBU-95): its call reads the prompt and every
// message as one line of standard input each and stays until standard input ends; its stream counts the results and
// the messages the CLI took (a message that comes during a turn joins it, one after a result starts another turn), the
// last result is the outcome. An adapter without it cannot be steered (Codex: `codex exec` reads its prompt once):
// werkbuch then makes a correction of the comments after the run.
type Steering interface {
	SteerCommand(job Job) *exec.Cmd
	SteerStream() CountingStream
	// Message is one message as a line of standard input.
	Message(text string) []byte
}

// Expecting is a stream told which servers of the organization the run has: one that does not connect, or one the
// CLI took from the machine instead, becomes a line of the log (spec MCP-Server 6).
type Expecting interface{ Expect(servers []string) }

// Environ is an adapter whose CLI reads values from its environment (Codex: headers and variables of the MCP servers),
// never from its arguments: the runner adds these to the environment of the call.
type Environ interface{ Env(job Job) []string }

// Machine is an adapter whose CLI merges a server of the organization with one of the same name it has from the machine
// or the project (Codex, and fails to start if their kinds differ): it names those, the runner leaves ours out and warns.
type Machine interface {
	Machine(ctx context.Context, job Job) []string
}

// CountingStream is the stream of a steered run.
type CountingStream interface {
	Stream
	// Results counts the results so far.
	Results() int
	// Taken counts the messages the CLI took so far.
	Taken() int
}

// SteerText is what the agent reads of a comment handed to its run (the contract names its first words).
func SteerText(s protocol.Steer) string {
	return "Comment from " + s.Author + ":\n\n" + s.Body
}

// For returns the adapter of a CLI, nil for one the runner does not know.
func For(cli string) Adapter {
	if a, ok := registry[cli]; ok {
		return a
	}
	return nil
}

var registry = map[string]Adapter{}

// Register adds an adapter (from the init of its package).
func Register(a Adapter) { registry[a.Name()] = a }

// Cut shortens text to max runes (werkbuch keeps at most protocol.EventTextMax per line).
func Cut(text string, max int) string {
	if utf8.RuneCountInString(text) <= max {
		return text
	}
	runes := []rune(text)
	return string(runes[:max-1]) + "…"
}

// ToolLine is the readable line of a tool call: its name and the one argument that says what it does.
func ToolLine(name string, input json.RawMessage) string {
	var fields map[string]any
	_ = json.Unmarshal(input, &fields)
	for _, key := range []string{"command", "file_path", "path", "pattern", "url", "query", "description"} {
		if v, ok := fields[key].(string); ok && v != "" {
			return Cut(name+": "+strings.TrimSpace(v), 300)
		}
	}
	if len(input) > 0 && string(input) != "{}" && string(input) != "null" {
		return Cut(name+" "+string(input), 300)
	}
	return name
}

// Werkbuch says whether a tool is one of werkbuch's (its MCP server offers `manage-work-items`), as name of an MCP tool
// `mcp__<server>__<tool>`; it returns the server.
func Werkbuch(tool string) (string, bool) {
	if !strings.HasPrefix(tool, "mcp__") {
		return "", false
	}
	rest := strings.TrimPrefix(tool, "mcp__")
	i := strings.Index(rest, "__")
	if i <= 0 {
		return "", false
	}
	server, name := rest[:i], rest[i+2:]
	if name == "manage-work-items" || strings.HasSuffix(name, "_manage-work-items") {
		return server, true
	}
	return "", false
}
