package claude

import (
	"encoding/json"
	"io"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"

	"github.com/baeroe/werkbuch/runner/internal/adapters"
	"github.com/baeroe/werkbuch/runner/internal/protocol"
)

func job(kind string, session *string) adapters.Job {
	var r protocol.Run
	r.Type, r.Light, r.Model, r.Prompt, r.SystemPrompt = kind, kind == "review" || kind == "comment", "haiku", "do it", "contract"
	r.Thread = &protocol.Thread{ID: "t", SessionID: session}
	return adapters.Job{Run: r, Binary: "/bin/claude", Dir: "/w", MCPConfig: "/tmp/x/mcp.json"}
}

func TestArgs(t *testing.T) {
	id := "sess-1"
	args := Args(job("correction", &id))
	for _, want := range [][]string{{"--model", "haiku"}, {"--mcp-config", "/tmp/x/mcp.json"}, {"--resume", "sess-1"}, {"--append-system-prompt", "contract"}, {"--output-format", "stream-json"}} {
		i := slices.Index(args, want[0])
		if i < 0 || args[i+1] != want[1] {
			t.Fatalf("%v lacks %v", args, want)
		}
	}
	if slices.Contains(args, "--effort") {
		t.Fatalf("an effort without one set: %v", args)
	}
	effort := job("task", nil)
	high := "high"
	effort.Run.Effort = &high
	if e := Args(effort); e[slices.Index(e, "--effort")+1] != "high" {
		t.Fatalf("%v lacks the effort", e)
	}
	if args[slices.Index(args, "--permission-mode")+1] != "bypassPermissions" || slices.Contains(args, "--allowedTools") {
		t.Fatalf("a code run bypasses the prompts: %v", args)
	}
	light := Args(job("review", nil))
	if light[slices.Index(light, "--permission-mode")+1] != "dontAsk" || slices.Contains(light, "bypassPermissions") {
		t.Fatalf("light %v", light)
	}
	if allowed := light[slices.Index(light, "--allowedTools")+1]; allowed != "Read(./**),mcp__werkbuch-run__*" {
		t.Fatalf("allowed %q", allowed)
	}
	withServers := job("review", nil)
	withServers.MCPServers = []string{"crm", "wiki"}
	if a := Args(withServers); a[slices.Index(a, "--allowedTools")+1] != "Read(./**),mcp__werkbuch-run__*,mcp__crm__*,mcp__wiki__*" {
		t.Fatalf("allowed %v", a)
	}
	if light[slices.Index(light, "--disallowedTools")+1] != "Bash,Write,Edit,MultiEdit,NotebookEdit" {
		t.Fatalf("%v", light)
	}
	round := job(protocol.Manage, nil)
	round.Run.Light = true
	if a := Args(round); a[slices.Index(a, "--allowedTools")+1] != "Read(./**),mcp__werkbuch-run__*,Bash" || a[slices.Index(a, "--disallowedTools")+1] != "Write,Edit,MultiEdit,NotebookEdit" {
		t.Fatalf("a round has a shell and nothing that writes: %v", a)
	}
	if slices.Contains(light, "--settings") {
		t.Fatalf("only a round has a sandbox: %v", light)
	}
	if i := slices.Index(light, "--setting-sources"); i < 0 || light[i+1] != "user" {
		t.Fatalf("a light run reads no settings of the repository: %v", light)
	}
	if slices.Contains(args, "--setting-sources") {
		t.Fatalf("a code run keeps the settings of its repository: %v", args)
	}
	private := t.TempDir()
	jr := job("review", nil)
	jr.Private = private
	withDir := Args(jr)
	if withDir[slices.Index(withDir, "--add-dir")+1] != private {
		t.Fatalf("the prepared context is readable: %v", withDir)
	}
	rules := strings.Split(withDir[slices.Index(withDir, "--allowedTools")+1], ",")
	if rules[0] != "Read(./**)" || rules[1] != "Read(/"+private+"/**)" || rules[len(rules)-1] != "mcp__werkbuch-run__*" {
		t.Fatalf("rules %v", rules)
	}
	for _, r := range rules {
		if r == "Read" || r == "Grep" || r == "Glob" || strings.HasPrefix(r, "Bash") {
			t.Fatalf("a rule without a path: %v", rules)
		}
	}
	if resolved, _ := filepath.EvalSymlinks(private); resolved != private && !slices.Contains(rules, "Read(/"+resolved+"/**)") {
		t.Fatalf("the resolved path is missing: %v", rules)
	}
	j := job("task", nil)
	j.SystemPromptFile = "/tmp/x/system-prompt.md"
	withFile := Args(j)
	if withFile[slices.Index(withFile, "--append-system-prompt-file")+1] != "/tmp/x/system-prompt.md" || slices.Contains(withFile, "--append-system-prompt") {
		t.Fatalf("file %v", withFile)
	}
	if slices.Contains(args, "--strict-mcp-config") {
		t.Fatal("the machine's servers stay (spec 8.1)")
	}
	if slices.Contains(Args(job("review", &id)), "--resume") {
		t.Fatal("a review never resumes")
	}
	if slices.Contains(Args(job("task", nil)), "--resume") {
		t.Fatal("no session, no resume")
	}
	cmd := Adapter{}.Command(job("task", nil))
	in, _ := io.ReadAll(cmd.Stdin)
	if cmd.Dir != "/w" || string(in) != "do it" || cmd.Path != "/bin/claude" {
		t.Fatalf("cmd %v %q", cmd, in)
	}
	if adapters.For("claude") == nil || adapters.For("nope") != nil {
		t.Fatal("registry")
	}
}

const sample = `{"type":"system","subtype":"init","session_id":"s-42","model":"claude-haiku","tools":["Bash","mcp__werkbuch-run__manage-work-items","mcp__skilltri__werkbuch_manage-work-items","mcp__skilltri__werkbuch_whoami"],"mcp_servers":[{"name":"werkbuch-run","status":"failed"}]}
not json at all
{"type":"assistant","message":{"content":[{"type":"text","text":"Reading WEBU-1"},{"type":"tool_use","name":"Bash","input":{"command":"git status"}},{"type":"tool_use","name":"mcp__werkbuch-run__work-items","input":{"action":"get"}}]}}
{"type":"user","message":{"content":[{"type":"tool_result","is_error":true,"content":"exit 1"},{"type":"tool_result","content":[{"type":"text","text":"fine"}]}]}}
{"type":"result","subtype":"success","is_error":false,"result":"Done: added a test.","session_id":"s-42","usage":{"input_tokens":10,"cache_read_input_tokens":5,"cache_creation_input_tokens":1,"output_tokens":7}}
`

func TestStream(t *testing.T) {
	s := Adapter{}.Stream()
	var kinds, texts []string
	for _, l := range strings.Split(sample, "\n") {
		for _, e := range s.Feed([]byte(l)) {
			kinds = append(kinds, e.Kind)
			texts = append(texts, e.Text)
		}
	}
	want := []string{"system", "error", "error", "system", "text", "tool", "tool", "error", "result"}
	if !slices.Equal(kinds, want) {
		t.Fatalf("kinds %v\n%v", kinds, texts)
	}
	if texts[5] != "Bash: git status" || !strings.Contains(texts[2], "skilltri") {
		t.Fatalf("texts %v", texts)
	}
	o := s.Outcome()
	if o.SessionID != "s-42" || o.Answer != "Done: added a test." || o.IsError || o.Usage.Input != 16 || o.Usage.Output != 7 || o.Usage.CacheRead != 5 || o.Usage.CacheWrite != 1 || !slices.Equal(o.Werkbuch, []string{"skilltri"}) {
		t.Fatalf("outcome %+v", o)
	}
}

func TestStreamError(t *testing.T) {
	s := Adapter{}.Stream()
	s.Feed([]byte(`{"type":"result","subtype":"error_max_turns","is_error":true}`))
	if o := s.Outcome(); !o.IsError || o.Error != "error_max_turns" {
		t.Fatalf("%+v", o)
	}
}

func TestFirstResultWins(t *testing.T) {
	s := &stream{}
	s.Feed([]byte(`{"type":"result","subtype":"success","result":"first"}`))
	if !s.Done() {
		t.Fatal("not done after the first result")
	}
	if ev := s.Feed([]byte(`{"type":"result","subtype":"success","result":"late"}`)); ev != nil || s.Outcome().Answer != "first" {
		t.Fatalf("a later result changed the outcome: %v %q", ev, s.Outcome().Answer)
	}
	if a := Args(job("task", nil)); a[slices.Index(a, "--disallowedTools")+1] != "Monitor" {
		t.Fatalf("Monitor not disallowed: %v", a)
	}
}

func TestASteeredRunTakesEveryResultAndCountsTheMessagesItTook(t *testing.T) {
	var a adapters.Adapter = Adapter{}
	steering, ok := a.(adapters.Steering)
	if !ok {
		t.Fatal("claude cannot be steered")
	}
	cmd := steering.SteerCommand(job("task", nil))
	if cmd.Stdin != nil || !slices.Contains(cmd.Args, "--replay-user-messages") || cmd.Args[slices.Index(cmd.Args, "--input-format")+1] != "stream-json" {
		t.Fatalf("cmd %v", cmd.Args)
	}
	msg := steering.Message("Comment from Mara:\n\nhi")
	if string(msg) != `{"type":"user","message":{"role":"user","content":[{"type":"text","text":"Comment from Mara:\n\nhi"}]}}`+"\n" {
		t.Fatalf("message %s", msg)
	}
	s := steering.SteerStream()
	replay := []byte(`{"type":"user","isReplay":true,"parent_tool_use_id":null,"message":{"role":"user","content":[{"type":"text","text":"Comment from Mara:\n\nhi"}]}}`)
	s.Feed(replay)
	// the prompt of a subagent and a tool result are no message the runner wrote
	s.Feed([]byte(`{"type":"user","parent_tool_use_id":"toolu_1","agent_id":"a1","message":{"role":"user","content":[{"type":"text","text":"reply with PING"}]}}`))
	s.Feed([]byte(`{"type":"user","message":{"content":[{"type":"tool_result","content":"ok"}]}}`))
	s.Feed([]byte(`{"type":"result","subtype":"error_max_turns","is_error":true,"usage":{"input_tokens":10,"cache_read_input_tokens":20,"output_tokens":1}}`))
	s.Feed(replay)
	s.Feed([]byte(`{"type":"result","subtype":"success","result":"second","usage":{"input_tokens":5,"cache_read_input_tokens":4,"cache_creation_input_tokens":3,"output_tokens":2}}`))
	if o := s.Outcome(); s.Results() != 2 || s.Taken() != 2 || o.Answer != "second" || o.IsError || o.Usage.Input != 42 || o.Usage.Output != 3 || o.Usage.CacheRead != 24 || o.Usage.CacheWrite != 3 {
		t.Fatalf("results %d taken %d outcome %+v", s.Results(), s.Taken(), o)
	}
	if adapters.SteerText(protocol.Steer{ID: "c", Author: "Mara", Body: "hi"}) != "Comment from Mara:\n\nhi" {
		t.Fatal("steer text")
	}
}

func TestServersOfTheOrganizationThatDoNotConnect(t *testing.T) {
	s := Adapter{}.SteerStream()
	s.(adapters.Expecting).Expect([]string{"crm", "wiki", "ticket", "gone"})
	init := `{"type":"system","subtype":"init","session_id":"s","mcp_servers":[{"name":"werkbuch-run","status":"connected","source":"dynamic"},{"name":"crm","status":"needs-auth","source":"dynamic"},{"name":"wiki","status":"connected","source":"dynamic"},{"name":"ticket","status":"connected","source":"project"}]}`
	var texts []string
	for _, e := range s.Feed([]byte(init)) {
		texts = append(texts, e.Kind+":"+e.Text)
	}
	want := []string{
		"system:session started",
		"error:MCP server crm: needs-auth; the run goes on without it",
		"error:MCP server ticket: the one of the machine (project) has the same name and is used instead of werkbuch's",
		"error:MCP server gone: not started; the run goes on without it",
	}
	if !slices.Equal(texts, want) {
		t.Fatalf("%q", texts)
	}
}

func TestTheShellOfARoundRunsInTheSandbox(t *testing.T) {
	round := job(protocol.Manage, nil)
	round.Run.Light, round.Private = true, "/p"
	a := Args(round)
	i := slices.Index(a, "--settings")
	if i < 0 {
		t.Fatalf("a round without a sandbox: %v", a)
	}
	var s struct {
		Sandbox struct {
			Enabled, FailIfUnavailable, AllowUnsandboxedCommands bool
			Filesystem                                           struct{ DenyRead, AllowRead, DenyWrite []string }
			Network                                              struct{ AllowedDomains []string }
		}
	}
	if err := json.Unmarshal([]byte(a[i+1]), &s); err != nil {
		t.Fatal(err)
	}
	b := s.Sandbox
	home, _ := os.UserHomeDir()
	if !b.Enabled || !b.FailIfUnavailable || b.AllowUnsandboxedCommands {
		t.Fatalf("the sandbox is required and has no way out: %+v", b)
	}
	if !slices.Contains(b.Filesystem.DenyRead, home) || !slices.Contains(b.Filesystem.DenyRead, strings.TrimRight(os.TempDir(), "/")) {
		t.Fatalf("the home and temporary folder are hidden: %v", b.Filesystem.DenyRead)
	}
	if !slices.Equal(b.Filesystem.AllowRead, []string{"/w", "/p"}) || !slices.Equal(b.Filesystem.DenyWrite, []string{"/w"}) {
		t.Fatalf("it reads its checkouts and private folder and writes no checkout: %+v", b.Filesystem)
	}
	if b.Network.AllowedDomains == nil || len(b.Network.AllowedDomains) > 0 {
		t.Fatalf("no host: %+v", b.Network)
	}
}
