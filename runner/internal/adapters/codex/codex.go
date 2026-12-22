// Package codex runs Codex headless (spec 7.8): `codex exec --json`, the prompt on standard input (`-`), `-m`, `resume
// <session>`, the server `werkbuch-run` through `-c mcp_servers.werkbuch-run.*` with the token in an environment
// variable (never an argument), in addition to the machine's servers (spec 8.1). Codex has no flag for a system prompt:
// the contract goes in front of the prompt (A494). Runs that change code bypass approvals and sandbox, light runs run in
// the read-only sandbox (A493), a round of the manager in a profile that hides the home and temporary folder instead (WEBU-281).
package codex

import (
	"context"
	"encoding/json"
	"os/exec"
	"regexp"
	"strconv"
	"strings"
	"time"

	"github.com/baeroe/werkbuch/runner/internal/adapters"
	"github.com/baeroe/werkbuch/runner/internal/mcpconfig"
	"github.com/baeroe/werkbuch/runner/internal/protocol"
)

func init() { adapters.Register(Adapter{}) }

// Adapter is Codex.
type Adapter struct{}

func (Adapter) Name() string { return "codex" }

// Args are the arguments of a run.
func Args(job adapters.Job) []string {
	args := []string{"exec", "--json", "--skip-git-repo-check"}
	if job.Run.Light {
		// read-only, and the working folder untrusted: Codex then ignores `.codex/` of the checked-out pull request
		// (project config, hooks, exec policies, A493)
		// a round takes the profile alone: next to `--sandbox read-only` `codex exec` keeps the read-only sandbox, which
		// reads everything (checked with Codex 0.179.0)
		if job.Run.Type == protocol.Manage {
			args = append(args, "-c", "permissions."+roundProfile+"="+Sandbox(job), "-c", "default_permissions="+toml(roundProfile))
		} else {
			args = append(args, "--sandbox", "read-only")
		}
		args = append(args, untrusted(job)...)
	} else {
		args = append(args, "--dangerously-bypass-approvals-and-sandbox")
	}
	if job.Run.Model != "" {
		args = append(args, "-m", job.Run.Model)
	}
	if job.Run.Werkbuch.MCPURL != "" && job.TokenEnv != "" {
		args = append(args,
			"-c", "mcp_servers.werkbuch-run.url="+strconv.Quote(job.Run.Werkbuch.MCPURL),
			"-c", "mcp_servers.werkbuch-run.bearer_token_env_var="+strconv.Quote(job.TokenEnv))
	}
	for i, e := range job.MCPEntries {
		args = append(args, "-c", "mcp_servers."+e.Name+"="+server(i, e))
	}
	if len(job.MCPEntries) > 0 {
		// the shell of the agent does not see the values (Codex hands everything else of its environment on)
		args = append(args, "-c", `shell_environment_policy.filters."`+envPrefix+`*"="exclude"`)
	}
	if id := job.Run.SessionID(); id != "" {
		args = append(args, "resume", id)
	}
	return append(args, "-")
}

func untrusted(job adapters.Job) []string {
	if !job.Run.Light || job.Dir == "" {
		return nil
	}
	// the folder goes in the value: Codex 0.179.0 splits the key of `-c` at every dot, also inside quotes; Codex merges
	// the table with the projects of the machine
	return []string{"-c", "projects={" + toml(job.Dir) + `={trust_level="untrusted"}}`}
}

// roundProfile is the permissions profile of a round of the manager; the whole table of `-c` replaces one of the
// machine with the same name.
const roundProfile = "werkbuch-round"

// Sandbox is the profile of a round's shell (adapters.Hidden; checked on macOS with `codex exec` of Codex 0.179.0, also
// against a `sandbox_mode` of the machine): it reads everything but the hidden folders, of those its checkouts and
// private folder, writes nothing and has no network.
func Sandbox(job adapters.Job) string {
	entries := []string{toml("/") + `="read"`}
	for _, d := range adapters.Hidden() {
		entries = append(entries, toml(d)+`="none"`)
	}
	for _, d := range adapters.Paths(job.Dir, job.Private) {
		entries = append(entries, toml(d)+`="read"`)
	}
	return "{filesystem={" + strings.Join(entries, ",") + "}}"
}

// Machine names the MCP servers Codex has without the run (`codex mcp list --json` in the working folder: the machine
// and a trusted project). Codex merges `-c mcp_servers.<name>=…` into one of them and refuses to start when the kinds
// differ (checked with Codex 0.174.0, A841). Without an answer it names none.
func (Adapter) Machine(ctx context.Context, job adapters.Job) []string {
	ctx, cancel := context.WithTimeout(ctx, 10*time.Second)
	defer cancel()
	cmd := exec.CommandContext(ctx, job.Binary, append([]string{"mcp", "list", "--json"}, untrusted(job)...)...)
	cmd.Dir = job.Dir
	// the answer holds the values of the machine's servers: only the names are read, nothing is logged
	out, err := cmd.Output()
	var list []struct {
		Name string `json:"name"`
	}
	if err != nil || json.Unmarshal(out, &list) != nil {
		return nil
	}
	names := make([]string, len(list))
	for i, s := range list {
		names[i] = s.Name
	}
	return names
}

// envPrefix starts the variables that carry the values of the MCP servers of the organization to Codex.
const envPrefix = "WERKBUCH_MCP_"

// LocalStartup is how long Codex waits for a local server (default 10 s): the first `npx` downloads its package.
const LocalStartup = 60

// server is one MCP server of the organization as an inline table: it replaces a server of the machine with the same
// name whole (keys of `-c` merge, a table does not). Values come from variables (`env_http_headers`, `env_vars`), never
// from the arguments; a local server gets its variables under its own prefix, `mcp-start` gives them their names back.
// The address is an argument: a key in its query lands on the command line (spec MCP-Server 6, the docs advise headers).
func server(i int, e mcpconfig.Entry) string {
	if e.URL != "" {
		headers := make([]string, len(e.Headers))
		for j, h := range e.Headers {
			headers[j] = toml(h.Name) + "=" + toml(headerEnv(i, j))
		}
		return "{url=" + toml(e.URL) + ",env_http_headers={" + strings.Join(headers, ",") + "}}"
	}
	args := make([]string, len(e.Args))
	for j, a := range e.Args {
		args[j] = toml(a)
	}
	vars := make([]string, len(e.Env))
	for j, v := range e.Env {
		vars[j] = toml(localPrefix(i) + v.Name)
	}
	return "{command=" + toml(e.Command) + ",args=[" + strings.Join(args, ",") + "],env_vars=[" + strings.Join(vars, ",") +
		"],env={" + mcpconfig.PrefixEnv + "=" + toml(localPrefix(i)) + "},startup_timeout_sec=" + strconv.Itoa(LocalStartup) + "}"
}

func headerEnv(i, j int) string { return envPrefix + strconv.Itoa(i) + "_HEADER_" + strconv.Itoa(j) }

func localPrefix(i int) string { return envPrefix + strconv.Itoa(i) + "_ENV_" }

// toml is a basic string of TOML (a JSON string is one).
func toml(s string) string {
	b, _ := json.Marshal(s)
	return string(b)
}

// Env carries the values of the MCP servers of the organization: headers and variables, each under its own name.
func (Adapter) Env(job adapters.Job) []string {
	var env []string
	for i, e := range job.MCPEntries {
		for j, h := range e.Headers {
			env = append(env, headerEnv(i, j)+"="+h.Value)
		}
		for _, v := range e.Env {
			env = append(env, localPrefix(i)+v.Name+"="+v.Value)
		}
	}
	return env
}

// Prompt is the contract, then the prompt.
func Prompt(run protocol.Run) string {
	if run.SystemPrompt == "" {
		return run.Prompt
	}
	return run.SystemPrompt + "\n\n---\n\n" + run.Prompt
}

func (Adapter) Command(job adapters.Job) *exec.Cmd {
	cmd := exec.Command(job.Binary, Args(job)...)
	cmd.Dir = job.Dir
	cmd.Stdin = strings.NewReader(Prompt(job.Run))
	return cmd
}

func (Adapter) Stream() adapters.Stream { return &stream{} }

type stream struct{ out adapters.Outcome }

type line struct {
	Type     string `json:"type"`
	ThreadID string `json:"thread_id"`
	Message  string `json:"message"`
	Item     struct {
		Type     string          `json:"type"`
		Text     string          `json:"text"`
		Command  string          `json:"command"`
		ExitCode *int            `json:"exit_code"`
		Server   string          `json:"server"`
		Tool     string          `json:"tool"`
		Changes  json.RawMessage `json:"changes"`
		Message  string          `json:"message"`
	} `json:"item"`
	Usage *struct {
		Input      int `json:"input_tokens"`
		Cached     int `json:"cached_input_tokens"`
		CacheWrite int `json:"cache_write_input_tokens"`
		Output     int `json:"output_tokens"`
	} `json:"usage"`
	Error *struct {
		Message string `json:"message"`
	} `json:"error"`
}

func ev(kind, text string) protocol.Event {
	return protocol.Event{Kind: kind, Text: adapters.Cut(text, protocol.EventTextMax), At: time.Now().UTC()}
}

func (s *stream) Feed(raw []byte) []protocol.Event {
	var l line
	if err := json.Unmarshal(raw, &l); err != nil || l.Type == "" {
		if t := strings.TrimSpace(string(raw)); t != "" {
			return []protocol.Event{ev(protocol.KindSystem, t)}
		}
		return nil
	}
	switch l.Type {
	case "thread.started":
		s.out.SessionID = l.ThreadID
		return []protocol.Event{ev(protocol.KindSystem, "session started")}
	case "item.completed":
		switch l.Item.Type {
		case "agent_message":
			s.out.Answer = strings.TrimSpace(l.Item.Text)
			return []protocol.Event{ev(protocol.KindText, s.out.Answer)}
		case "command_execution":
			text := "shell: " + l.Item.Command
			if l.Item.ExitCode != nil && *l.Item.ExitCode != 0 {
				text += " (exit " + strconv.Itoa(*l.Item.ExitCode) + ")"
			}
			return []protocol.Event{ev(protocol.KindTool, adapters.Cut(text, 300))}
		case "mcp_tool_call":
			if l.Item.Server != "werkbuch-run" && (l.Item.Tool == "manage-work-items" || strings.HasSuffix(l.Item.Tool, "_manage-work-items")) {
				s.out.Werkbuch = append(s.out.Werkbuch, l.Item.Server)
			}
			return []protocol.Event{ev(protocol.KindTool, l.Item.Server+": "+l.Item.Tool)}
		case "file_change":
			return []protocol.Event{ev(protocol.KindTool, adapters.Cut("files: "+string(l.Item.Changes), 300))}
		case "error":
			return []protocol.Event{ev(protocol.KindError, l.Item.Message)}
		}
	case "turn.completed":
		// the usage is the total of the thread (`usage.total`), earlier runs of a resumed session included: the last one
		// counts, werkbuch subtracts the earlier runs (WEBU-107); `input_tokens` already holds the cached tokens
		if l.Usage != nil {
			s.out.Usage = &protocol.Usage{Input: l.Usage.Input, Output: l.Usage.Output, CacheRead: l.Usage.Cached, CacheWrite: l.Usage.CacheWrite}
		}
		return []protocol.Event{ev(protocol.KindResult, s.out.Answer)}
	case "turn.failed", "error":
		msg := l.Message
		if l.Error != nil {
			msg = l.Error.Message
		}
		s.out.IsError, s.out.Error = true, msg
		s.out.Transient, s.out.RetryAfter = Classify(msg, time.Now())
		return []protocol.Event{ev(protocol.KindError, msg)}
	}
	return nil
}

var (
	transient = regexp.MustCompile(`(?i)hit your usage limit|last status: (429|5\d\d)|unexpected status (429|5\d\d)|high demand|stream disconnected|error sending request|connection (failed|reset|refused)|timed out`)
	// Codex names the reset of its usage limit in local time: `3:04 PM` today, else `Dec 2nd, 2026 3:04 PM`
	tryAgain = regexp.MustCompile(`try again at (?:([A-Z][a-z]{2}) (\d{1,2})(?:st|nd|rd|th), (\d{4}) )?(\d{1,2}):(\d{2}) ([AP]M)`)
)

// Classify says whether the error of a run may pass by itself (WEBU-96, fixtures in testdata): the usage limit (with
// the time it resets), a 429 or 5xx Codex gave up on, high demand, a lost connection. Anything else (unknown model, no
// login, another 4xx) is permanent.
func Classify(msg string, now time.Time) (bool, *time.Time) {
	if !transient.MatchString(msg) {
		return false, nil
	}
	m := tryAgain.FindStringSubmatch(msg)
	if m == nil {
		return true, nil
	}
	clock := m[4] + ":" + m[5] + " " + m[6]
	if m[1] != "" {
		at, err := time.ParseInLocation("Jan 2 2006 3:04 PM", m[1]+" "+m[2]+" "+m[3]+" "+clock, now.Location())
		if err != nil {
			return true, nil
		}
		return true, &at
	}
	t, err := time.ParseInLocation("3:04 PM", clock, now.Location())
	if err != nil {
		return true, nil
	}
	at := time.Date(now.Year(), now.Month(), now.Day(), t.Hour(), t.Minute(), 0, 0, now.Location())
	if at.Before(now) {
		at = at.AddDate(0, 0, 1)
	}
	return true, &at
}

// Done is false: Codex ends its run itself (no background tasks wake its session).
func (s *stream) Done() bool { return false }

func (s *stream) Outcome() adapters.Outcome { return s.out }
