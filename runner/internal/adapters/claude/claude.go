// Package claude runs Claude Code headless (spec 7.8): `claude -p --output-format stream-json --verbose`, the prompt on
// standard input, the contract appended to the system prompt from a private file, `--model`, `--effort`, `--resume <session>`, the
// server `werkbuch-run` through `--mcp-config` in addition to the machine's own servers (no `--strict-mcp-config`, spec
// 8.1, 8.7). Runs that change code bypass the permission prompts; light runs (`review`, `comment`) only get reading
// tools (A493), a round of the manager a shell in a sandbox besides. A code run is steered (WEBU-95): `--input-format stream-json`, standard input stays open for comments
// of people until the last message has its result.
package claude

import (
	"encoding/json"
	"os/exec"
	"slices"
	"strings"
	"time"

	"github.com/baeroe/werkbuch/runner/internal/adapters"
	"github.com/baeroe/werkbuch/runner/internal/protocol"
)

func init() { adapters.Register(Adapter{}) }

// Adapter is Claude Code.
type Adapter struct{}

func (Adapter) Name() string { return "claude" }

// Args are the arguments of a run.
func Args(job adapters.Job) []string {
	args := []string{"-p", "--output-format", "stream-json", "--verbose"}
	if job.Run.Light {
		// only the settings of the runner's user: `.claude/settings.json` of the checked-out pull request could allow
		// tools and add hooks that run whatever the mode (A493)
		allowed, denied := adapters.ReadRules(job.Private, job.MCPServers), adapters.WriteTools
		args = append(args, "--setting-sources", "user", "--permission-mode", "dontAsk")
		// a round of the manager has a shell for `git log`, searching and reading its checkouts: its environment has no
		// token, and it runs in the sandbox of Claude Code (spec Klaus 8.2, WEBU-281)
		if job.Run.Type == protocol.Manage {
			allowed, denied = append(allowed, "Bash"), slices.DeleteFunc(slices.Clone(denied), func(t string) bool { return t == "Bash" })
			args = append(args, "--settings", Sandbox(job))
		}
		args = append(args, "--allowedTools", strings.Join(allowed, ","), "--disallowedTools", strings.Join(denied, ","))
		if job.Private != "" {
			args = append(args, "--add-dir", job.Private)
		}
	} else {
		// background tasks wake the session after its result and would overwrite it (WEBU-55)
		args = append(args, "--permission-mode", "bypassPermissions", "--disallowedTools", "Monitor")
	}
	if job.Run.Model != "" {
		args = append(args, "--model", job.Run.Model)
	}
	if job.Run.Effort != nil {
		args = append(args, "--effort", *job.Run.Effort)
	}
	if job.MCPConfig != "" {
		args = append(args, "--mcp-config", job.MCPConfig)
	}
	switch {
	case job.SystemPromptFile != "":
		args = append(args, "--append-system-prompt-file", job.SystemPromptFile)
	case job.Run.SystemPrompt != "":
		args = append(args, "--append-system-prompt", job.Run.SystemPrompt)
	}
	if id := job.Run.SessionID(); id != "" {
		args = append(args, "--resume", id)
	}
	return args
}

// Sandbox are the settings of the sandbox of a round's shell (adapters.Hidden; checked on macOS with Claude Code
// 2.1.332): reading the hidden folders but its checkouts and private folder fails, writing and chmod in the checkouts
// fail, and so does every connection (no host allowed, `dontAsk` refuses the rest). Without a working sandbox (Linux
// without bubblewrap and socat) Claude Code refuses to start, and no command runs outside it.
func Sandbox(job adapters.Job) string {
	type filesystem struct {
		DenyRead  []string `json:"denyRead"`
		AllowRead []string `json:"allowRead"`
		DenyWrite []string `json:"denyWrite"`
	}
	type network struct {
		AllowedDomains []string `json:"allowedDomains"`
	}
	type sandbox struct {
		Enabled                  bool       `json:"enabled"`
		FailIfUnavailable        bool       `json:"failIfUnavailable"`
		AllowUnsandboxedCommands bool       `json:"allowUnsandboxedCommands"`
		Filesystem               filesystem `json:"filesystem"`
		Network                  network    `json:"network"`
	}
	settings, _ := json.Marshal(struct {
		Sandbox sandbox `json:"sandbox"`
	}{sandbox{true, true, false, filesystem{adapters.Hidden(), adapters.Paths(job.Dir, job.Private), adapters.Paths(job.Dir)}, network{[]string{}}}})
	return string(settings)
}

func (a Adapter) Command(job adapters.Job) *exec.Cmd {
	cmd := exec.Command(job.Binary, Args(job)...)
	cmd.Dir = job.Dir
	cmd.Stdin = strings.NewReader(job.Run.Prompt)
	return cmd
}

func (Adapter) Stream() adapters.Stream { return &stream{} }

// SteerCommand is the call of a steered run (WEBU-95): `--input-format stream-json`, the prompt and the comments as
// user messages on standard input, each echoed when Claude Code takes it (`--replay-user-messages`, a message during a
// turn joins that turn); Claude Code ends when standard input does.
func (Adapter) SteerCommand(job adapters.Job) *exec.Cmd {
	cmd := exec.Command(job.Binary, append(Args(job), "--input-format", "stream-json", "--replay-user-messages")...)
	cmd.Dir = job.Dir
	return cmd
}

// SteerStream takes every result: each answers a message, the last is the outcome.
func (Adapter) SteerStream() adapters.CountingStream { return &stream{steer: true} }

// Message is a user message of stream-json, one line.
func (Adapter) Message(text string) []byte {
	type part struct {
		Type string `json:"type"`
		Text string `json:"text"`
	}
	type message struct {
		Role    string `json:"role"`
		Content []part `json:"content"`
	}
	line, _ := json.Marshal(struct {
		Type    string  `json:"type"`
		Message message `json:"message"`
	}{"user", message{"user", []part{{"text", text}}}})
	return append(line, '\n')
}

type stream struct {
	out     adapters.Outcome
	done    bool
	steer   bool
	results int
	taken   int
	// reset is when a window of the subscription that rejected requests resets (`rate_limit_event`)
	reset *time.Time
	// servers are the servers of the organization in the config of the run
	servers []string
}

// Expect names the servers of the organization in the run.
func (s *stream) Expect(servers []string) { s.servers = servers }

// Results counts the results so far (a steered run).
func (s *stream) Results() int { return s.results }

// Taken counts the messages Claude Code echoed (a steered run).
func (s *stream) Taken() int { return s.taken }

// Done tells the first result is in: later ones (a background task waking the session) change nothing and the run ends.
func (s *stream) Done() bool { return s.done }

type block struct {
	Type    string          `json:"type"`
	Text    string          `json:"text"`
	Name    string          `json:"name"`
	Input   json.RawMessage `json:"input"`
	IsError bool            `json:"is_error"`
	Content json.RawMessage `json:"content"`
}

type line struct {
	Type       string   `json:"type"`
	IsReplay   bool     `json:"isReplay"`
	Subtype    string   `json:"subtype"`
	SessionID  string   `json:"session_id"`
	Model      string   `json:"model"`
	Tools      []string `json:"tools"`
	MCPServers []struct {
		Name   string `json:"name"`
		Status string `json:"status"`
		Source string `json:"source"`
	} `json:"mcp_servers"`
	Message struct {
		Content []block `json:"content"`
	} `json:"message"`
	Result         string `json:"result"`
	IsError        bool   `json:"is_error"`
	APIErrorStatus int    `json:"api_error_status"`
	TerminalReason string `json:"terminal_reason"`
	RateLimitInfo  *struct {
		Status   string `json:"status"`
		ResetsAt int64  `json:"resetsAt"`
	} `json:"rate_limit_info"`
	Usage *struct {
		Input         int `json:"input_tokens"`
		Output        int `json:"output_tokens"`
		CacheRead     int `json:"cache_read_input_tokens"`
		CacheCreation int `json:"cache_creation_input_tokens"`
	} `json:"usage"`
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
	if l.SessionID != "" {
		s.out.SessionID = l.SessionID
	}
	var events []protocol.Event
	switch l.Type {
	case "rate_limit_event":
		if i := l.RateLimitInfo; i != nil && i.Status == "rejected" && i.ResetsAt > 0 {
			at := time.Unix(i.ResetsAt, 0).UTC()
			s.reset = &at
		}
	case "system":
		if l.Subtype != "init" {
			return nil
		}
		text := "session started"
		if l.Model != "" {
			text += " with " + l.Model
		}
		events = append(events, ev(protocol.KindSystem, text))
		for _, server := range l.MCPServers {
			if server.Name == "werkbuch-run" && server.Status != "connected" {
				events = append(events, ev(protocol.KindError, "MCP server werkbuch-run: "+server.Status))
			}
		}
		// a server of the organization that does not connect leaves the run going; one of the machine with the same
		// name stays behind the one of `--mcp-config` (source `dynamic`, checked with Claude Code 2.1.332), else a warning
		for _, name := range s.servers {
			status, source := "not started", ""
			for _, server := range l.MCPServers {
				if server.Name == name {
					status, source = server.Status, server.Source
				}
			}
			switch {
			case source != "" && source != "dynamic":
				events = append(events, ev(protocol.KindError, "MCP server "+name+": the one of the machine ("+source+") has the same name and is used instead of werkbuch's"))
			case status != "connected":
				events = append(events, ev(protocol.KindError, "MCP server "+name+": "+status+"; the run goes on without it"))
			}
		}
		seen := map[string]bool{}
		for _, tool := range l.Tools {
			if server, ok := adapters.Werkbuch(tool); ok && server != "werkbuch-run" && !seen[server] {
				seen[server] = true
				s.out.Werkbuch = append(s.out.Werkbuch, server)
				events = append(events, ev(protocol.KindError, "MCP server "+server+" reaches werkbuch past the run token; switch it off for the runner"))
			}
		}
	case "assistant":
		for _, b := range l.Message.Content {
			switch b.Type {
			case "text":
				if t := strings.TrimSpace(b.Text); t != "" {
					events = append(events, ev(protocol.KindText, t))
					s.out.Answer = t
				}
			case "tool_use":
				events = append(events, ev(protocol.KindTool, adapters.ToolLine(b.Name, b.Input)))
			}
		}
	case "user":
		// a message of the runner, echoed by --replay-user-messages; the prompt of a subagent is a user text without it
		if s.steer && l.IsReplay {
			s.taken++
		}
		for _, b := range l.Message.Content {
			if b.Type == "tool_result" && b.IsError {
				events = append(events, ev(protocol.KindError, adapters.Cut(contentText(b.Content), 500)))
			}
		}
	case "result":
		if s.done && !s.steer {
			return nil
		}
		// the first result with content (or an error) is the final one; a steered run takes every result, the last decides
		s.done = l.IsError || strings.TrimSpace(l.Result) != ""
		s.results++
		if s.steer {
			s.out.IsError, s.out.Error = false, ""
		}
		if l.Usage != nil {
			usage := protocol.Usage{Input: l.Usage.Input + l.Usage.CacheRead + l.Usage.CacheCreation, Output: l.Usage.Output, CacheRead: l.Usage.CacheRead, CacheWrite: l.Usage.CacheCreation}
			if s.steer && s.out.Usage != nil {
				usage.Input += s.out.Usage.Input
				usage.Output += s.out.Usage.Output
				usage.CacheRead += s.out.Usage.CacheRead
				usage.CacheWrite += s.out.Usage.CacheWrite
			}
			s.out.Usage = &usage
		}
		if t := strings.TrimSpace(l.Result); t != "" {
			s.out.Answer = t
		}
		if l.IsError || (l.Subtype != "" && l.Subtype != "success") {
			s.out.IsError = true
			s.out.Error = strings.TrimSpace(l.Result)
			if s.out.Error == "" {
				s.out.Error = l.Subtype
			}
			s.out.Transient, s.out.RetryAfter = Classify(l.APIErrorStatus, l.TerminalReason, s.out.Error, s.reset)
			events = append(events, ev(protocol.KindError, s.out.Error))
		} else {
			events = append(events, ev(protocol.KindResult, s.out.Answer))
		}
	}
	return events
}

// Classify says whether the error of a result may pass by itself (WEBU-96, fixtures in testdata): Claude Code gave up
// after its own attempts on a 429, a 5xx (529 overloaded) or a missing connection (`API Error: …` without a status).
// A 429 waits for the reset of a window of the subscription that rejected requests; the window alone makes no error
// transient (WEBU-151). Anything else (unknown model, no login, another 4xx, an error that is not the API's) is permanent.
func Classify(status int, terminal, text string, reset *time.Time) (bool, *time.Time) {
	switch {
	case status == 429:
		return true, reset
	case status >= 500:
		return true, nil
	case status == 0 && terminal == "api_error" && strings.HasPrefix(text, "API Error:"):
		return true, nil
	}
	return false, nil
}

func contentText(raw json.RawMessage) string {
	var text string
	if json.Unmarshal(raw, &text) == nil {
		return text
	}
	var parts []block
	if json.Unmarshal(raw, &parts) == nil {
		var out []string
		for _, p := range parts {
			out = append(out, p.Text)
		}
		return strings.Join(out, "\n")
	}
	return string(raw)
}

func (s *stream) Outcome() adapters.Outcome { return s.out }
