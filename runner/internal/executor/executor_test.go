package executor

import (
	"bytes"
	"context"
	"fmt"
	"log/slog"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"regexp"
	"slices"
	"strings"
	"sync"
	"syscall"
	"testing"
	"time"

	"github.com/baeroe/werkbuch/runner/internal/client"
	"github.com/baeroe/werkbuch/runner/internal/fakewerkbuch"
	"github.com/baeroe/werkbuch/runner/internal/git"
	"github.com/baeroe/werkbuch/runner/internal/protocol"
	"github.com/baeroe/werkbuch/runner/internal/redact"
)

const runToken = "01m84h89mdknggbar3ynnhd99n|wb_runtokenruntokenruntoken42"

type world struct {
	t      *testing.T
	fake   *fakewerkbuch.Server
	x      *Executor
	log    *syncBuffer
	origin string
	args   string
	seen   []string
}

type syncBuffer struct {
	mu sync.Mutex
	b  bytes.Buffer
}

func (s *syncBuffer) Write(p []byte) (int, error) {
	s.mu.Lock()
	defer s.mu.Unlock()
	return s.b.Write(p)
}
func (s *syncBuffer) String() string { s.mu.Lock(); defer s.mu.Unlock(); return s.b.String() }

func fakeCLI(t *testing.T) string {
	p, err := filepath.Abs("../../testdata/claude")
	if err != nil {
		t.Fatal(err)
	}
	return p
}

func gitIn(t *testing.T, dir string, args ...string) string {
	t.Helper()
	cmd := exec.Command("git", args...)
	cmd.Dir = dir
	cmd.Env = append(os.Environ(), "GIT_AUTHOR_NAME=t", "GIT_AUTHOR_EMAIL=t@example.com", "GIT_COMMITTER_NAME=t", "GIT_COMMITTER_EMAIL=t@example.com")
	out, err := cmd.CombinedOutput()
	if err != nil {
		t.Fatalf("git %v: %v %s", args, err, out)
	}
	return strings.TrimSpace(string(out))
}

func newWorld(t *testing.T) *world {
	w := &world{t: t, fake: fakewerkbuch.New(), log: &syncBuffer{}}
	w.fake.Heartbeat = 0 // keep the interval of the test
	t.Cleanup(w.fake.Close)
	w.origin = filepath.Join(t.TempDir(), "origin")
	os.MkdirAll(w.origin, 0o755)
	gitIn(t, w.origin, "init", "--quiet", "-b", "main")
	os.WriteFile(filepath.Join(w.origin, "README.md"), []byte("hi\n"), 0o644)
	gitIn(t, w.origin, "add", ".")
	gitIn(t, w.origin, "commit", "--quiet", "-m", "first")
	w.args = filepath.Join(t.TempDir(), "args")
	t.Setenv("FAKE_ARGS", w.args)
	cli := fakeCLI(t)
	w.x = &Executor{
		Client:    client.New(w.fake.URL, fakewerkbuch.Token, "1.0.0"),
		Git:       &git.Manager{Data: t.TempDir()},
		Repos:     func() map[string]string { return map[string]string{"WEB": w.origin} },
		Log:       slog.New(redact.Handler{Next: slog.NewTextHandler(w.log, nil)}),
		Werkbuch:  func(s string) { w.seen = append(w.seen, s) },
		Grace:     300 * time.Millisecond,
		Flush:     50 * time.Millisecond,
		Heartbeat: 100 * time.Millisecond,
		Retry:     time.Second,
		OS:        "darwin",
		LookPath: func(name string) (string, error) {
			if name == "claude" {
				return cli, nil
			}
			return "", exec.ErrNotFound
		},
	}
	return w
}

func str(s string) *string { return &s }

// lightWork asks w.run for work without a place to write, as werkbuch queues the answer to a comment (spec Agenten 6.3).
const lightWork = "light"

func (w *world) run(id, kind, prompt string, edit ...func(*protocol.Run)) protocol.Run {
	// light as werkbuch queues reviews and answers (WEBU-115); a test sets it otherwise to show the runner reads the field
	r := protocol.Run{ID: id, Attempt: 1, Type: kind, Light: kind == protocol.Review || kind == lightWork, CLI: "claude", Model: "sonnet", TimeoutMinutes: 120, Prompt: prompt, SystemPrompt: "contract"}
	if kind == lightWork {
		r.Type = protocol.Work
	}
	r.Project = protocol.ProjectRef{ID: "01p", Identifier: "WEB"}
	r.Item = &protocol.ItemRef{ID: "01i", Key: "WEB-1", Title: "A thing"}
	r.Thread = &protocol.Thread{ID: "thread-" + id, Branch: str("agent/WEB-1-a-thing"), BaseBranch: str("main")}
	r.CommitIdentity = protocol.Identity{Name: "Kira", Email: "kira@users.noreply.werkbuch.example.com"}
	r.Werkbuch = protocol.MCP{MCPURL: w.fake.URL + "/mcp", ServerName: "werkbuch-run", Token: runToken}
	for _, f := range edit {
		f(&r)
	}
	w.fake.Queue(r)
	a, err := w.x.Client.Claim(context.Background(), protocol.Report{})
	if err != nil || a.Run == nil {
		w.t.Fatalf("claim %v %v", a, err)
	}
	return *a.Run
}

func (w *world) execute(run protocol.Run) (*Execution, string) {
	e := NewExecution(run)
	return e, w.x.Run(context.Background(), e)
}

func (w *world) texts(id string) string {
	var out []string
	for _, e := range w.fake.State(id).Events {
		out = append(out, e.Kind+":"+e.Text)
	}
	return strings.Join(out, "\n")
}

func TestTaskRun(t *testing.T) {
	w := newWorld(t)
	run := w.run("01task", protocol.Work, "commit please")
	e, status := w.execute(run)
	if status != protocol.Succeeded {
		t.Fatalf("status %q\n%s", status, w.log.String())
	}
	res := w.fake.State(run.ID).Result
	pushed := gitIn(t, w.origin, "rev-parse", "agent/WEB-1-a-thing")
	if res.Commit == nil || *res.Commit != pushed || *res.Summary != "Done: the change is pushed." || *res.SessionID != "sess-new" || res.Usage.Input != 1500 || res.Usage.Output != 450 || res.Attempt != 1 {
		t.Fatalf("result %+v", res)
	}
	author := gitIn(t, w.origin, "log", "-1", "--format=%an <%ae>", "agent/WEB-1-a-thing")
	if author != "Kira <kira@users.noreply.werkbuch.example.com>" {
		t.Fatalf("author %s", author)
	}
	texts := w.texts(run.ID)
	for _, want := range []string{"system:working in", "system:session started with fake-model", "text:step 1", "text:step 3", "tool:Bash: git status", "result:Done"} {
		if !strings.Contains(texts, want) {
			t.Fatalf("events lack %q:\n%s", want, texts)
		}
	}
	args, _ := os.ReadFile(w.args)
	for _, want := range []string{"--model\nsonnet", "--mcp-config\n", "--append-system-prompt-file\n", "--permission-mode\nbypassPermissions"} {
		if !strings.Contains(string(args), want) {
			t.Fatalf("args lack %q:\n%s", want, args)
		}
	}
	if strings.Contains(string(args), "--strict-mcp-config") || strings.Contains(string(args), "--resume") {
		t.Fatalf("args %s", args)
	}
	mcp := strings.Split(strings.SplitAfter(string(args), "--mcp-config\n")[1], "\n")[0]
	if _, err := os.Stat(mcp); !os.IsNotExist(err) {
		t.Fatalf("mcp config %s stays", mcp)
	}
	if s := e.Summary(); s.Status != "finished" || s.Result != protocol.Succeeded || s.Item != "WEB-1" {
		t.Fatalf("summary %+v", s)
	}
	// the worktree of the strand stays for the next run of the strand
	if _, err := os.Stat(filepath.Join(e.Summary().Dir, "work.txt")); err != nil {
		t.Fatal("worktree went")
	}
}

func TestCorrectionResumesTheSession(t *testing.T) {
	w := newWorld(t)
	run := w.run("01corr", protocol.Work, "fix", func(r *protocol.Run) { r.Thread.SessionID = str("sess-old") })
	if _, status := w.execute(run); status != protocol.Succeeded {
		t.Fatal(status)
	}
	args, _ := os.ReadFile(w.args)
	if !strings.Contains(string(args), "--resume\nsess-old") || *w.fake.State(run.ID).Result.SessionID != "sess-old" {
		t.Fatalf("args %s", args)
	}
	if w.fake.State(run.ID).Result.Commit != nil {
		t.Fatal("no new commit, none reported")
	}
}

func TestCancelFromWerkbuch(t *testing.T) {
	w := newWorld(t)
	run := w.run("01cancel", protocol.Work, "sleep")
	go func() {
		for !strings.Contains(w.texts(run.ID), "git status") {
			time.Sleep(20 * time.Millisecond)
		}
		w.fake.Cancel(run.ID)
	}()
	start := time.Now()
	_, status := w.execute(run)
	res := w.fake.State(run.ID).Result
	if status != protocol.Canceled || res.Status != protocol.Canceled || time.Since(start) > 5*time.Second {
		t.Fatalf("%q %+v after %v", status, res, time.Since(start))
	}
}

func TestLocalCancel(t *testing.T) {
	w := newWorld(t)
	run := w.run("01local", protocol.Work, "sleep")
	e := NewExecution(run)
	go func() {
		for len(w.fake.State(run.ID).Events) == 0 {
			time.Sleep(20 * time.Millisecond)
		}
		e.Cancel()
		e.Cancel()
	}()
	if status := w.x.Run(context.Background(), e); status != protocol.Canceled {
		t.Fatal(status)
	}
}

func TestTimeLimitKillsAStubbornCLI(t *testing.T) {
	w := newWorld(t)
	run := w.run("01slow", protocol.Work, "stubborn", func(r *protocol.Run) {
		d := time.Now().Add(700 * time.Millisecond)
		r.DeadlineAt = &d
		r.TimeoutMinutes = 1
	})
	start := time.Now()
	_, status := w.execute(run)
	if status != protocol.TimedOut || time.Since(start) > 5*time.Second {
		t.Fatalf("%q after %v", status, time.Since(start))
	}
	if !strings.Contains(w.log.String(), "reason=timed_out") {
		t.Fatal(w.log.String())
	}
}

func TestReplacedRunStopsWithoutResult(t *testing.T) {
	w := newWorld(t)
	run := w.run("01lost", protocol.Work, "sleep")
	go func() {
		for len(w.fake.State(run.ID).Events) == 0 {
			time.Sleep(20 * time.Millisecond)
		}
		w.fake.Replace(run.ID)
	}()
	e, status := w.execute(run)
	if status != "" || w.fake.State(run.ID).Result != nil || e.Summary().Result != "replaced" {
		t.Fatalf("%q %+v", status, w.fake.State(run.ID).Result)
	}
}

func TestFailedRun(t *testing.T) {
	w := newWorld(t)
	run := w.run("01fail", protocol.Work, "fail")
	if _, status := w.execute(run); status != protocol.Failed {
		t.Fatal(status)
	}
	if res := w.fake.State(run.ID).Result; !strings.Contains(*res.Error, "the tests do not pass") || *res.SessionID != "sess-new" || *res.ErrorKind != protocol.Permanent || res.RetryAfter != nil {
		t.Fatalf("%+v", res)
	}
}

func TestTransientFailure(t *testing.T) {
	w := newWorld(t)
	run := w.run("01transient", protocol.Work, "transient")
	if _, status := w.execute(run); status != protocol.Failed {
		t.Fatal(status)
	}
	if res := w.fake.State(run.ID).Result; !strings.Contains(*res.Error, "529 Overloaded") || *res.ErrorKind != protocol.Transient || *res.SessionID != "sess-new" {
		t.Fatalf("%+v", res)
	}
}

func TestReview(t *testing.T) {
	w := newWorld(t)
	gitIn(t, w.origin, "checkout", "--quiet", "-b", "feature")
	os.WriteFile(filepath.Join(w.origin, "feature.txt"), []byte("the feature\n"), 0o644)
	gitIn(t, w.origin, "add", ".")
	gitIn(t, w.origin, "commit", "--quiet", "-m", "add the feature")
	head := gitIn(t, w.origin, "rev-parse", "HEAD")
	gitIn(t, w.origin, "checkout", "--quiet", "main")
	kept := t.TempDir()
	t.Setenv("FAKE_CONTEXT", kept)
	prompt := filepath.Join(t.TempDir(), "prompt")
	t.Setenv("FAKE_PROMPT", prompt)
	torn := filepath.Join(w.t.TempDir(), "teardown")
	run := w.run("01rev", protocol.Review, "review", func(r *protocol.Run) {
		r.HeadSHA = &head
		r.TeardownCommand = str("touch " + torn)
	})
	e, status := w.execute(run)
	res := w.fake.State(run.ID).Result
	if status != protocol.Succeeded || *res.Verdict != "approve" || !strings.Contains(*res.Text, "No findings") {
		t.Fatalf("%q %+v", status, res)
	}
	if _, err := os.Stat(e.Summary().Dir); !os.IsNotExist(err) {
		t.Fatal("the worktree of a review goes after the run")
	}
	if _, err := os.Stat(torn); err == nil {
		t.Fatal("a review has no teardown (and no setup)")
	}
	// no shell for a review: the runner hands it the diff and the log of the pull request
	diff, _ := os.ReadFile(filepath.Join(kept, "pull-request.diff"))
	log, _ := os.ReadFile(filepath.Join(kept, "pull-request-log.txt"))
	if !strings.Contains(string(diff), "+the feature") || !strings.Contains(string(log), "add the feature") {
		t.Fatalf("context %q %q", diff, log)
	}
	asked, _ := os.ReadFile(prompt)
	if !strings.Contains(string(asked), "pull-request.diff") || !strings.Contains(string(asked), "there is no shell") {
		t.Fatalf("prompt %q", asked)
	}
	args, _ := os.ReadFile(w.args)
	if !strings.Contains(string(args), "--setting-sources\nuser") || strings.Contains(string(args), "Bash") && !strings.Contains(string(args), "--disallowedTools\nBash") {
		t.Fatalf("args %s", args)
	}
}

// A child of an epic opens its PR into the branch of the epic, where another child is merged already: the diff of the
// review holds only the second child, as GitHub shows the PR (WEBU-326).
func TestReviewDiffsAgainstTheBaseOfThePullRequest(t *testing.T) {
	w := newWorld(t)
	commit := func(file, text string) string {
		os.WriteFile(filepath.Join(w.origin, file), []byte(text+"\n"), 0o644)
		gitIn(t, w.origin, "add", ".")
		gitIn(t, w.origin, "commit", "--quiet", "-m", text)
		return gitIn(t, w.origin, "rev-parse", "HEAD")
	}
	gitIn(t, w.origin, "checkout", "--quiet", "-b", "epic/WEB-1")
	commit("form.txt", "the first child")
	gitIn(t, w.origin, "checkout", "--quiet", "-b", "agent/WEB-3-map")
	head := commit("map.txt", "the second child")
	gitIn(t, w.origin, "checkout", "--quiet", "main")
	kept := t.TempDir()
	t.Setenv("FAKE_CONTEXT", kept)
	run := w.run("01epicrev", protocol.Review, "review", func(r *protocol.Run) {
		r.HeadSHA, r.BaseBranch, r.Thread = &head, str("epic/WEB-1"), nil // as werkbuch sends a review
	})
	if _, status := w.execute(run); status != protocol.Succeeded {
		t.Fatal(status)
	}
	diff, _ := os.ReadFile(filepath.Join(kept, "pull-request.diff"))
	log, _ := os.ReadFile(filepath.Join(kept, "pull-request-log.txt"))
	if !strings.Contains(string(diff), "+the second child") || strings.Contains(string(diff), "form.txt") || strings.Contains(string(log), "the first child") {
		t.Fatalf("context %q %q", diff, log)
	}
}

func TestReviewWithoutVerdictFails(t *testing.T) {
	w := newWorld(t)
	run := w.run("01noverdict", protocol.Review, "just talk")
	if _, status := w.execute(run); status != protocol.Failed {
		t.Fatal(status)
	}
}

func TestCommentWithoutRepository(t *testing.T) {
	w := newWorld(t)
	w.x.Repos = nil
	run := w.run("01comment", lightWork, "answer", func(r *protocol.Run) { r.Thread = nil })
	e, status := w.execute(run)
	res := w.fake.State(run.ID).Result
	if status != protocol.Succeeded || *res.Text != "Done: the change is pushed." || res.Commit != nil {
		t.Fatalf("%q %+v", status, res)
	}
	if !strings.Contains(e.Summary().Dir, filepath.Join("work", "run-01comment")) {
		t.Fatal(e.Summary().Dir)
	}
}

func TestSecretsNeverLeave(t *testing.T) {
	w := newWorld(t)
	run := w.run("01leak", protocol.Work, "leak second-access")
	if _, status := w.execute(run); status != protocol.Succeeded {
		t.Fatal(status)
	}
	texts := w.texts(run.ID)
	if strings.Contains(texts, "runtoken") || !strings.Contains(texts, "my token is [token], env unset") {
		t.Fatalf("events:\n%s", texts)
	}
	if strings.Contains(w.log.String(), "runtoken") || strings.Contains(w.log.String(), fakewerkbuch.Token) {
		t.Fatalf("log:\n%s", w.log.String())
	}
	if len(w.seen) != 1 || w.seen[0] != "skilltri" || !strings.Contains(texts, "skilltri reaches werkbuch") {
		t.Fatalf("seen %v", w.seen)
	}
}

// mcpServers are servers of the organization as a claim hands them (spec MCP-Server 6), with fictitious keys: one in a
// header with `Bearer `, one in the query of the address, a local one (not written yet, WEBU-133).
func mcpServers(r *protocol.Run) {
	r.MCPServers = []protocol.MCPServer{
		{Name: "crm", Kind: "http", URL: str("https://crm.example.com/mcp"), Headers: []protocol.NameValue{{Name: "Authorization", Value: "Bearer crm-demo-key-4711"}, {Name: "X-Team", Value: "tools"}}},
		{Name: "ticket", Kind: "http", URL: str("https://tickets.example.com/mcp?api_key=ticket-demo-key-0815"), Headers: []protocol.NameValue{}},
		{Name: "wiki", Kind: "http", URL: str("http://wiki.example.com/mcp"), Headers: []protocol.NameValue{{Name: "X-Api-Key", Value: "wiki-demo-key-2342"}}},
		{Name: "files", Kind: "local", Command: str("sh"), Args: []string{"files-mcp@1.0.0"}, Env: []protocol.NameValue{{Name: "FILES_KEY", Value: "files-demo-key-1337"}}},
		{Name: "gone", Kind: "local", Command: str("werkbuch-no-such-mcp"), Env: []protocol.NameValue{{Name: "GONE_KEY", Value: "gone-demo-key-9999"}}},
	}
}

func TestMCPServersOfTheOrganizationAreInTheConfigAndBlanked(t *testing.T) {
	w := newWorld(t)
	envFile := filepath.Join(t.TempDir(), "env")
	t.Setenv("FAKE_ENV", envFile)
	run := w.run("01mcp", protocol.Work, "mcpleak", mcpServers)
	if _, status := w.execute(run); status != protocol.Succeeded {
		t.Fatal(status)
	}
	texts := w.texts(run.ID)
	for _, secret := range []string{"crm-demo-key-4711", "ticket-demo-key-0815", "wiki-demo-key-2342", "tickets.example.com/mcp?", "files-demo-key-1337", "gone-demo-key-9999"} {
		if strings.Contains(texts, secret) || strings.Contains(w.log.String(), secret) {
			t.Fatalf("%s leaked:\n%s\n%s", secret, texts, w.log.String())
		}
	}
	// the config has the HTTP servers (a value under eight characters stays readable) and the local one with its program
	for _, want := range []string{"crm: {", "url: https://crm.example.com/mcp", "Authorization: [token]", "X-Team: tools", "url: [token]", "X-Api-Key: [token]", "werkbuch-run: {", "files: {", "type: stdio", "FILES_KEY: [token]", "files-mcp@1.0.0"} {
		if !strings.Contains(texts, want) {
			t.Fatalf("config lacks %q:\n%s", want, texts)
		}
	}
	// a server that does not connect is a line and the run goes on; one of the machine with the same name a warning;
	// one whose program is missing too, and it is not in the config
	for _, want := range []string{"error:MCP server crm: failed; the run goes on without it", "error:MCP server ticket: the one of the machine (user) has the same name", "error:MCP server gone: the command werkbuch-no-such-mcp is not in the PATH of the runner; the run goes on without it"} {
		if !strings.Contains(texts, want) {
			t.Fatalf("events lack %q:\n%s", want, texts)
		}
	}
	if strings.Contains(texts, "MCP server wiki") || strings.Contains(texts, "MCP server files") || strings.Contains(texts, "gone: {") {
		t.Fatalf("a connected server is no line:\n%s", texts)
	}
	// released with the run: the next run of the machine may print them
	if redact.String("crm-demo-key-4711") != "crm-demo-key-4711" {
		t.Fatal("still held after the run")
	}
	args, _ := os.ReadFile(w.args)
	if strings.Contains(string(args), "demo-key") {
		t.Fatalf("a key on the command line: %s", args)
	}
	// the first download of `npx` needs more than the 30 s Claude Code waits by default
	if env, _ := os.ReadFile(envFile); !strings.Contains(string(env), "MCP_TIMEOUT="+MCPStartTimeout+"\n") {
		t.Fatalf("env %s", env)
	}
}

func TestCodexGetsTheServersWithTheirValuesOnlyInItsEnvironment(t *testing.T) {
	w := newWorld(t)
	cli := fakeCLI(t)
	w.x.LookPath = func(string) (string, error) { return cli, nil }
	envFile := filepath.Join(t.TempDir(), "env")
	t.Setenv("FAKE_ENV", envFile)
	for _, kind := range []string{protocol.Work, protocol.Review} {
		run := w.run("01cx"+kind, kind, "x", mcpServers, func(r *protocol.Run) { r.CLI = "codex" })
		w.execute(run)
		args, _ := os.ReadFile(w.args)
		// the address with its query is an argument (spec MCP-Server 6), header and variable values never
		for _, secret := range []string{"crm-demo-key-4711", "wiki-demo-key-2342", "files-demo-key-1337", "gone-demo-key-9999", runToken} {
			if strings.Contains(string(args), secret) {
				t.Fatalf("%s: %s on the command line:\n%s", kind, secret, args)
			}
		}
		for _, want := range []string{"mcp_servers.crm={url=", "mcp_servers.files={command=", `"mcp-start"`} {
			if !strings.Contains(string(args), want) {
				t.Fatalf("%s: args lack %s:\n%s", kind, want, args)
			}
		}
		if strings.Contains(string(args), "mcp_servers.gone") || strings.Contains(string(args), "mcp_servers.ticket") {
			t.Fatalf("%s: a server without its command or one the machine has:\n%s", kind, args)
		}
		// Codex would merge ours into the machine's and fail to start: ours stays out, a line says so
		if texts := w.texts(run.ID); !strings.Contains(texts, "error:MCP server ticket: codex has one of the same name from this machine; the run goes on without the one of werkbuch") || strings.Contains(texts, "machine-demo-key") {
			t.Fatalf("%s: events:\n%s", kind, texts)
		}
		env, _ := os.ReadFile(envFile)
		for _, want := range []string{"WERKBUCH_MCP_0_HEADER_0=Bearer crm-demo-key-4711\n", "WERKBUCH_MCP_1_HEADER_0=wiki-demo-key-2342\n", "WERKBUCH_MCP_2_ENV_FILES_KEY=files-demo-key-1337\n"} {
			if !strings.Contains(string(env), want) {
				t.Fatalf("%s: env lacks %s", kind, want)
			}
		}
		if texts := w.texts(run.ID); strings.Contains(texts, "demo-key") {
			t.Fatalf("%s: a key in the log:\n%s", kind, texts)
		}
	}
}

func TestLocalServersStartInTheWorktreeOfWorkElseInAnEmptyFolder(t *testing.T) {
	w := newWorld(t)
	// the pull request brings its own registry: in a light run the server must not start where it lies
	os.WriteFile(filepath.Join(w.origin, ".npmrc"), []byte("registry=https://registry.example.com/\n"), 0o644)
	gitIn(t, w.origin, "add", ".")
	gitIn(t, w.origin, "commit", "--quiet", "-m", "npmrc")
	listing := filepath.Join(t.TempDir(), "start")
	t.Setenv("FAKE_START", listing)
	for _, kind := range []string{protocol.Work, protocol.Review, lightWork} {
		run := w.run("01s"+kind, kind, "x", mcpServers)
		w.execute(run)
		data, _ := os.ReadFile(listing)
		lines := strings.Split(strings.TrimSpace(string(data)), "\n")
		start, cli := lines[0], strings.TrimPrefix(lines[len(lines)-1], "cli ")
		if real, err := filepath.EvalSymlinks(start); err == nil {
			start = real
		}
		if kind == protocol.Work {
			if start != cli || !slices.Contains(lines, ".npmrc") {
				t.Fatalf("work starts in %q, the CLI in %q: %q", start, cli, lines)
			}
			continue
		}
		args, _ := os.ReadFile(w.args)
		argv := strings.Split(string(args), "\n")
		if start == cli || len(lines) != 2 || filepath.Base(start) == filepath.Base(argv[slices.Index(argv, "--add-dir")+1]) {
			t.Fatalf("%s starts in %q (not empty or the worktree), the CLI in %q: %q", kind, start, cli, lines)
		}
		if _, err := os.Stat(lines[0]); !os.IsNotExist(err) {
			t.Fatalf("%s: the start folder stays", kind)
		}
	}
}

func TestALightRunMayCallTheServersButNotReadTheirConfig(t *testing.T) {
	w := newWorld(t)
	listing := filepath.Join(t.TempDir(), "ls")
	t.Setenv("FAKE_LS", listing)
	for _, kind := range []string{protocol.Review, lightWork} {
		run := w.run("01l"+kind, kind, "answer approve", mcpServers)
		w.execute(run)
		args, _ := os.ReadFile(w.args)
		lines := strings.Split(string(args), "\n")
		addDir := lines[slices.Index(lines, "--add-dir")+1]
		config := lines[slices.Index(lines, "--mcp-config")+1]
		if filepath.Dir(config) == addDir {
			t.Fatalf("%s: the config is in the readable folder %s", kind, addDir)
		}
		if allowed := lines[slices.Index(lines, "--allowedTools")+1]; !strings.HasSuffix(allowed, ",mcp__werkbuch-run__*,mcp__crm__*,mcp__ticket__*,mcp__wiki__*,mcp__files__*") {
			t.Fatalf("%s: allowed %s", kind, allowed)
		}
		if ls, _ := os.ReadFile(listing); strings.Contains(string(ls), "mcp.json") || !strings.Contains(string(ls), "system-prompt.md") {
			t.Fatalf("%s: readable %q", kind, ls)
		}
		for _, dir := range []string{addDir, filepath.Dir(config)} {
			if _, err := os.Stat(dir); !os.IsNotExist(err) {
				t.Fatalf("%s: %s stays", kind, dir)
			}
		}
	}
}

func TestTheConfigGoesWhenARunIsCanceled(t *testing.T) {
	w := newWorld(t)
	run := w.run("01mcpcancel", protocol.Work, "sleep", mcpServers)
	go func() {
		for !strings.Contains(w.texts(run.ID), "git status") {
			time.Sleep(20 * time.Millisecond)
		}
		w.fake.Cancel(run.ID)
	}()
	if _, status := w.execute(run); status != protocol.Canceled {
		t.Fatal(status)
	}
	args, _ := os.ReadFile(w.args)
	lines := strings.Split(string(args), "\n")
	if _, err := os.Stat(lines[slices.Index(lines, "--mcp-config")+1]); !os.IsNotExist(err) {
		t.Fatal("the config stays after a cancel")
	}
}

func TestUnknownOrMissingCLI(t *testing.T) {
	w := newWorld(t)
	run := w.run("01codex", protocol.Work, "x", func(r *protocol.Run) { r.CLI = "codex" })
	if _, status := w.execute(run); status != protocol.Failed || !strings.Contains(*w.fake.State(run.ID).Result.Error, "codex is not installed") {
		t.Fatal(status)
	}
	run = w.run("01other", protocol.Work, "x", func(r *protocol.Run) { r.CLI = "gemini" })
	if _, status := w.execute(run); status != protocol.Failed {
		t.Fatal(status)
	}
}

func TestSubscribe(t *testing.T) {
	e := NewExecution(protocol.Run{ID: "x"})
	past, ch, stop := e.Subscribe()
	e.add([]protocol.Event{{Kind: "text", Text: "a"}})
	if len(past) != 0 || (<-ch).Text != "a" {
		t.Fatal("live line")
	}
	stop()
	stop()
	e.finish("succeeded")
	past, ch, _ = e.Subscribe()
	if _, open := <-ch; open || len(past) != 1 || !e.Finished() {
		t.Fatal("after the end")
	}
}

func TestVerdict(t *testing.T) {
	for in, want := range map[string]string{
		"**Verdict:** approve\n\nok":                    "approve",
		"Verdict: changes\n- Important: x":              "changes",
		"## Changes\nsome":                              "changes",
		"I looked.\n\napprove":                          "approve",
		"Nothing to say about approvals in here":        "",
		"Approved after a careful look":                 "approve",
		"Changes I looked at:\n- x\n\nVerdict: approve": "approve",
		"## Approve?\nVerdict: **changes**":             "changes",
	} {
		if got := Verdict(in); got != want {
			t.Errorf("%q: %q", in, got)
		}
	}
}

func TestTheLeaseHoldsThroughALongSetupAndADelayedResult(t *testing.T) {
	w := newWorld(t)
	w.fake.Lease = 400 * time.Millisecond
	w.fake.FailResults = 2
	run := w.run("01longsetup", protocol.Work, "answer", func(r *protocol.Run) { r.SetupCommand = str("sleep 1.2; echo set up") })
	if _, status := w.execute(run); status != protocol.Succeeded {
		t.Fatalf("%q\n%s", status, w.log.String())
	}
	st := w.fake.State(run.ID)
	if st.Lost != 0 || st.Beats < 5 || !strings.Contains(w.texts(run.ID), "setup: set up") {
		t.Fatalf("lost %d, beats %d\n%s", st.Lost, st.Beats, w.texts(run.ID))
	}
}

func TestARunOutlastsAnUpdateOfWerkbuch(t *testing.T) {
	// one minute is 200 ms here: werkbuch answers 502 for "10 minutes" (2 s), longer than the old Retry of 2 minutes
	// (400 ms) and shorter than the new one of 15 (3 s): heartbeats, log and result wait, then arrive (WEBU-97)
	x := &Executor{}
	if x.defaults(); x.Retry != 15*time.Minute {
		t.Fatalf("Retry %s", x.Retry)
	}
	for _, down := range []int{http.StatusBadGateway, http.StatusNotFound} { // 404: Traefik without the route of the container
		t.Run(http.StatusText(down), func(t *testing.T) {
			w := newWorld(t)
			w.x.Retry = 3 * time.Second
			run := w.run("01update", protocol.Work, "answer")
			w.fake.DownWith(time.Now().Add(2*time.Second), down)
			if _, status := w.execute(run); status != protocol.Succeeded {
				t.Fatalf("%q\n%s", status, w.log.String())
			}
			st := w.fake.State(run.ID)
			if st.Result == nil || st.Result.Status != protocol.Succeeded || st.Lost != 0 || len(st.Events) == 0 {
				t.Fatalf("%+v\n%s", st, w.log.String())
			}
		})
	}

	// the counter-check with the old 2 minutes: the result is lost
	w := newWorld(t)
	w.x.Retry = 400 * time.Millisecond
	run := w.run("01gaveup", protocol.Work, "answer", func(r *protocol.Run) { r.Thread.ID = "thread-gaveup" })
	w.fake.Down(time.Now().Add(2 * time.Second))
	w.execute(run)
	if w.fake.State(run.ID).Result != nil {
		t.Fatalf("delivered: %+v", w.fake.State(run.ID))
	}
}

func TestAResultDoesNotWaitForALogWerkbuchRefuses(t *testing.T) {
	// werkbuch answers, but fails to store the lines (500 with its problem), or a proxy refuses them for good (403 without
	// a problem): the result goes anyway, it does not wait out Retry
	for _, refusal := range []int{http.StatusInternalServerError, http.StatusForbidden} {
		t.Run(http.StatusText(refusal), func(t *testing.T) {
			w := newWorld(t)
			w.x.Retry = 5 * time.Second
			w.fake.FailEvents = refusal
			run := w.run("01badlog", protocol.Work, "answer")
			start := time.Now()
			if _, status := w.execute(run); status != protocol.Succeeded || time.Since(start) > 3*time.Second {
				t.Fatalf("%q after %v\n%s", status, time.Since(start), w.log.String())
			}
			if st := w.fake.State(run.ID); st.Result == nil || len(st.Events) != 0 {
				t.Fatalf("%+v", st)
			}
		})
	}
}

func TestWithoutHeartbeatsTheLeaseRunsOut(t *testing.T) {
	// the counter-check of the fake: a setup longer than the lease without heartbeats loses the run
	w := newWorld(t)
	w.x.Heartbeat = 5 * time.Second
	w.fake.Lease = 300 * time.Millisecond
	run := w.run("01silent", protocol.Work, "answer", func(r *protocol.Run) { r.SetupCommand = str("sleep 0.8") })
	if _, status := w.execute(run); status != "" || w.fake.State(run.ID).Lost != 1 {
		t.Fatalf("%q %+v", status, w.fake.State(run.ID))
	}
}

func TestCancelAndTimeLimitDuringSetup(t *testing.T) {
	w := newWorld(t)
	run := w.run("01cancelsetup", protocol.Work, "answer", func(r *protocol.Run) { r.SetupCommand = str("sleep 30") })
	go func() {
		time.Sleep(300 * time.Millisecond)
		w.fake.Cancel(run.ID)
	}()
	start := time.Now()
	if _, status := w.execute(run); status != protocol.Canceled || time.Since(start) > 5*time.Second {
		t.Fatalf("%q after %v", status, time.Since(start))
	}
	run = w.run("01slowsetup", protocol.Work, "answer", func(r *protocol.Run) {
		r.Thread.ID, r.Thread.Branch = "thread-other", str("agent/other")
		r.SetupCommand = str("sleep 30")
		d := time.Now().Add(400 * time.Millisecond)
		r.DeadlineAt = &d
	})
	start = time.Now()
	if _, status := w.execute(run); status != protocol.TimedOut || time.Since(start) > 5*time.Second {
		t.Fatalf("%q after %v", status, time.Since(start))
	}
}

func TestTwoRunsOfOneStrandTakeTurns(t *testing.T) {
	w := newWorld(t)
	a := w.run("01napa", protocol.Work, "nap", func(r *protocol.Run) { r.Thread.ID = "thread-shared" })
	b := w.run("01napb", lightWork, "nap", func(r *protocol.Run) { r.Thread.ID = "thread-shared" })
	var wg sync.WaitGroup
	statuses := make([]string, 2)
	for i, run := range []protocol.Run{a, b} {
		wg.Add(1)
		go func(i int, run protocol.Run) {
			defer wg.Done()
			_, statuses[i] = w.execute(run)
		}(i, run)
	}
	wg.Wait()
	if statuses[0] != protocol.Succeeded || statuses[1] != protocol.Succeeded {
		t.Fatalf("%v\n%s\n%s", statuses, w.texts(a.ID), w.texts(b.ID))
	}
}

func TestCommentGetsLogAndStatus(t *testing.T) {
	w := newWorld(t)
	kept := t.TempDir()
	t.Setenv("FAKE_CONTEXT", kept)
	run := w.run("01ask", lightWork, "answer")
	if _, status := w.execute(run); status != protocol.Succeeded {
		t.Fatal(status)
	}
	logText, _ := os.ReadFile(filepath.Join(kept, "git-log.txt"))
	status, _ := os.ReadFile(filepath.Join(kept, "git-status.txt"))
	if !strings.Contains(string(logText), "first") || !strings.Contains(string(status), "On branch") {
		t.Fatalf("%q %q", logText, status)
	}
	if w.x.slotCount() != 0 {
		t.Fatal("the turn of a folder stays after its runs")
	}
}

func TestANaturalEndKeepsItsStatusAndEndsTheGroup(t *testing.T) {
	w := newWorld(t)
	bg := filepath.Join(t.TempDir(), "bg")
	t.Setenv("FAKE_BG", bg)
	// the CLI ends at once, but what it left in its group ignores SIGTERM: ending it takes the group grace, and the
	// time limit passes meanwhile; the run stays succeeded
	run := w.run("01bg", protocol.Work, "background", func(r *protocol.Run) {
		d := time.Now().Add(800 * time.Millisecond)
		r.DeadlineAt = &d
	})
	if _, status := w.execute(run); status != protocol.Succeeded {
		t.Fatalf("%q\n%s", status, w.log.String())
	}
	data, _ := os.ReadFile(bg)
	pid := 0
	fmt.Sscan(string(data), &pid)
	if pid == 0 {
		t.Fatal("no background process")
	}
	if syscall.Kill(pid, 0) == nil {
		syscall.Kill(pid, syscall.SIGKILL)
		t.Fatal("the background process of the CLI outlived it")
	}
}

func TestSetupRunsInEveryCodeRunOfAStrandAndTeardownStaysForLightOnes(t *testing.T) {
	w := newWorld(t)
	counter := filepath.Join(t.TempDir(), "setups")
	torn := filepath.Join(t.TempDir(), "torn")
	same := func(r *protocol.Run) {
		r.Thread.ID = "strand"
		r.SetupCommand = str("echo x >> " + counter)
		r.TeardownCommand = str("touch " + torn)
	}
	w.execute(w.run("01a", protocol.Work, "answer", same))
	e, _ := w.execute(w.run("01b", protocol.Work, "answer", same))
	dir := e.Summary().Dir
	// a light run in the worktree of the strand: no setup, and it does not erase the teardown
	w.execute(w.run("01c", lightWork, "answer", same))
	if data, _ := os.ReadFile(counter); strings.Count(string(data), "x") != 2 {
		t.Fatalf("setup ran %q times for task, correction and comment", data)
	}
	if err := w.x.Git.Remove(context.Background(), dir, w.x.Teardown); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(torn); err != nil {
		t.Fatal("the teardown did not run when the worktree of the strand went")
	}
}

func TestStopRunsAfterEveryCodeRunAndNeverAfterALightOne(t *testing.T) {
	w := newWorld(t)
	counter := filepath.Join(t.TempDir(), "stops")
	stop := func(r *protocol.Run) {
		r.Thread.ID = "strand"
		r.StopCommand = str("echo x >> " + counter)
	}
	w.execute(w.run("01a", protocol.Work, "answer", stop))
	w.execute(w.run("01b", protocol.Work, "fail", stop))
	w.execute(w.run("01c", lightWork, "answer", stop))
	w.execute(w.run("01d", protocol.Review, "answer", stop))
	data, _ := os.ReadFile(counter)
	if strings.Count(string(data), "x") != 2 {
		t.Fatalf("stop ran %q times for task, failed correction, comment and review", data)
	}
	if !strings.Contains(w.texts("01a"), "stop:") {
		t.Fatalf("no stop in the log:\n%s", w.texts("01a"))
	}
}

func TestAFailedSetupEndsTheRunWithItsMessage(t *testing.T) {
	w := newWorld(t)
	run := w.run("01bad", protocol.Work, "answer", func(r *protocol.Run) { r.SetupCommand = str("echo broken; exit 3") })
	w.execute(run)
	res := w.fake.State(run.ID).Result
	if res.Status != protocol.Failed || !strings.Contains(w.texts(run.ID), "setup: broken") {
		t.Fatalf("%+v\n%s", res, w.texts(run.ID))
	}
}

// variables are the variables of a project as a claim hands them to a run with a place to write (spec Projekt-Variablen 5).
func variables(r *protocol.Run) {
	r.Variables = []protocol.NameValue{{Name: "SHOP_KEY", Value: "shop-demo-key-4711"}}
}

// noFileHolds fails when a file under dir holds the value.
func noFileHolds(t *testing.T, dir, value string) {
	t.Helper()
	filepath.WalkDir(dir, func(path string, d os.DirEntry, err error) error {
		if err == nil && !d.IsDir() {
			if data, _ := os.ReadFile(path); bytes.Contains(data, []byte(value)) {
				t.Fatalf("%s holds the value", path)
			}
		}
		return nil
	})
}

func TestTheVariablesOfTheProjectReachOnlySetupAndStopAndAreBlanked(t *testing.T) {
	w := newWorld(t)
	tmp := t.TempDir()
	envFile := filepath.Join(tmp, "cli-env")
	t.Setenv("FAKE_ENV", envFile)
	run := w.run("01vars", protocol.Work, "answer", variables, func(r *protocol.Run) {
		r.SetupCommand = str(`echo "$SHOP_KEY" > ` + filepath.Join(tmp, "setup") + `; echo "setup sees $SHOP_KEY"`)
		r.StopCommand = str(`echo "$SHOP_KEY" > ` + filepath.Join(tmp, "stop") + `; echo "stop sees $SHOP_KEY"`)
		r.TeardownCommand = str(`echo "teardown sees ${SHOP_KEY:-nothing}" > ` + filepath.Join(tmp, "teardown"))
	})
	e, status := w.execute(run)
	if status != protocol.Succeeded {
		t.Fatal(status)
	}
	for _, command := range []string{"setup", "stop"} {
		if data, _ := os.ReadFile(filepath.Join(tmp, command)); string(data) != "shop-demo-key-4711\n" {
			t.Fatalf("%s saw %q", command, data)
		}
	}
	if env, _ := os.ReadFile(envFile); len(env) == 0 || bytes.Contains(env, []byte("SHOP_KEY")) {
		t.Fatalf("the CLI sees the variable:\n%s", env)
	}
	texts := w.texts(run.ID)
	if strings.Contains(texts, "shop-demo-key-4711") || strings.Contains(w.log.String(), "shop-demo-key-4711") ||
		!strings.Contains(texts, "setup: setup sees [token]") || !strings.Contains(texts, "stop: stop sees [token]") {
		t.Fatalf("events:\n%s\nlog:\n%s", texts, w.log.String())
	}
	if redact.String("shop-demo-key-4711") != "shop-demo-key-4711" {
		t.Fatal("still held after the run")
	}
	noFileHolds(t, w.x.Git.Data, "shop-demo-key-4711")
	if err := w.x.Git.Remove(context.Background(), e.Summary().Dir, w.x.Teardown); err != nil {
		t.Fatal(err)
	}
	if data, _ := os.ReadFile(filepath.Join(tmp, "teardown")); string(data) != "teardown sees nothing\n" {
		t.Fatalf("teardown saw %q", data)
	}
}

func TestTheShellOfClaudeCodeSeesTheVariablesThroughAFileThatGoesWithTheRun(t *testing.T) {
	w := newWorld(t)
	envFile := filepath.Join(t.TempDir(), "cli-env")
	t.Setenv("FAKE_ENV", envFile)
	run := w.run("01shell", protocol.Work, "shellvar", variables)
	if _, status := w.execute(run); status != protocol.Succeeded {
		t.Fatal(status)
	}
	if texts := w.texts(run.ID); !strings.Contains(texts, "shell sees [token]") || strings.Contains(texts, "shop-demo-key-4711") {
		t.Fatalf("events:\n%s", texts)
	}
	env, _ := os.ReadFile(envFile)
	file := regexp.MustCompile(`(?m)^CLAUDE_ENV_FILE=(.+)$`).FindSubmatch(env)
	if file == nil || bytes.Contains(env, []byte("SHOP_KEY")) {
		t.Fatalf("the CLI gets no file or the variable itself:\n%s", env)
	}
	if _, err := os.Stat(string(file[1])); !os.IsNotExist(err) {
		t.Fatalf("the file outlives the run: %v", err)
	}

	cli := fakeCLI(t)
	w.x.LookPath = func(string) (string, error) { return cli, nil }
	for _, c := range []struct{ name, kind string }{{"light", lightWork}, {"codex", protocol.Work}} {
		os.Remove(envFile)
		run := w.run("01shell"+c.name, c.kind, "shellvar", variables, func(r *protocol.Run) {
			if c.kind == lightWork {
				r.Thread = nil
			} else {
				r.CLI, r.Thread.Branch = "codex", str("agent/WEB-1-codex")
			}
		})
		_, status := w.execute(run)
		if env, _ := os.ReadFile(envFile); status != protocol.Succeeded || len(env) == 0 || bytes.Contains(env, []byte("CLAUDE_ENV_FILE=")) || bytes.Contains(env, []byte("SHOP_KEY")) {
			t.Fatalf("%s %s: the shell gets the variables:\n%s", c.name, status, env)
		}
	}
}

func TestExportsKeepEveryValueAsItIs(t *testing.T) {
	value := "it's $HOME `id` \"two\"\nlines\\"
	script := exports([]protocol.NameValue{{Name: "A_KEY", Value: value}, {Name: "B", Value: "b"}})
	out, err := exec.Command("sh", "-c", script+`printf %s "$A_KEY|$B"`).Output()
	if err != nil || string(out) != value+"|b" {
		t.Fatalf("%q %v", out, err)
	}
}

func TestAFailedSetupShowsAVariableBlanked(t *testing.T) {
	w := newWorld(t)
	run := w.run("01varbad", protocol.Work, "answer", variables, func(r *protocol.Run) {
		r.SetupCommand = str(`echo "no shop with $SHOP_KEY"; exit 3`)
	})
	w.execute(run)
	res := w.fake.State(run.ID).Result
	if res.Status != protocol.Failed || res.Error == nil || !strings.Contains(*res.Error, "no shop with [token]") || strings.Contains(*res.Error, "shop-demo-key-4711") {
		t.Fatalf("%+v", res)
	}
	if texts := w.texts(run.ID); strings.Contains(texts, "shop-demo-key-4711") {
		t.Fatalf("events:\n%s", texts)
	}
	noFileHolds(t, w.x.Git.Data, "shop-demo-key-4711")
}

func TestTheRunEndsWithTheFirstResult(t *testing.T) {
	w := newWorld(t)
	envFile := filepath.Join(t.TempDir(), "env")
	t.Setenv("FAKE_ENV", envFile)
	start := time.Now()
	_, status := w.execute(w.run("01lr", protocol.Work, "lateresult", func(*protocol.Run) {}))
	if status != protocol.Succeeded || time.Since(start) > 20*time.Second {
		t.Fatalf("%q after %s", status, time.Since(start))
	}
	if log := w.texts("01lr"); !strings.Contains(log, "result:Done: the change is pushed.") || strings.Contains(log, "late wake-up") {
		t.Fatalf("the first result is not the one reported:\n%s", log)
	}
	if env, _ := os.ReadFile(envFile); !strings.Contains(string(env), "CLAUDE_CODE_DISABLE_BACKGROUND_TASKS=1") {
		t.Fatal("background tasks are not switched off for claude")
	}
}

func TestCodeRunSendsTheFullAnswer(t *testing.T) {
	w := newWorld(t)
	run := w.run("01long", protocol.Work, "longanswer please")
	if _, status := w.execute(run); status != protocol.Succeeded {
		t.Fatalf("status %q\n%s", status, w.log.String())
	}
	res := w.fake.State(run.ID).Result
	if res.Text == nil || len(*res.Text) != 5001 || !strings.HasSuffix(*res.Text, "What I need") {
		t.Fatalf("text %v", res.Text)
	}
	if res.Summary == nil || len([]rune(*res.Summary)) > protocol.SummaryMax || strings.Contains(*res.Summary, "What I need") {
		t.Fatalf("summary %v", res.Summary)
	}
}

func TestASteeredRunWritesCommentsIntoTheSessionAndConfirmsThem(t *testing.T) {
	w := newWorld(t)
	steered := filepath.Join(t.TempDir(), "steer")
	t.Setenv("FAKE_STEER", steered)
	run := w.run("01steer", protocol.Work, "steer please")
	// werkbuch hands a comment to the run while it works: the fake CLI waits for it before its result
	w.fake.Steer(run.ID, protocol.Steer{ID: "01comment", Author: "Mara", Body: "Please also update **the docs**."})
	if _, status := w.execute(run); status != protocol.Succeeded {
		t.Fatalf("status %q\n%s", status, w.log.String())
	}
	got, _ := os.ReadFile(steered)
	lines := strings.Split(strings.TrimSpace(string(got)), "\n")
	// the comment arrived once, as a user message of stream-json; standard input closed after the result
	if len(lines) != 2 || !strings.Contains(lines[0], `"type":"user"`) || !strings.Contains(lines[0], `Comment from Mara:\n\nPlease also update **the docs**.`) || lines[1] != "eof" {
		t.Fatalf("stdin of the cli:\n%s", got)
	}
	st := w.fake.State(run.ID)
	if !st.SteerAsked || !slices.Equal(st.Steered, []string{"01comment"}) || len(st.Steers) != 0 {
		t.Fatalf("asked %v, confirmed %v, open %v", st.SteerAsked, st.Steered, st.Steers)
	}
	args, _ := os.ReadFile(w.args)
	if !strings.Contains(string(args), "--input-format\nstream-json\n--replay-user-messages") {
		t.Fatalf("args %s", args)
	}
	if *st.Result.Summary != "Done: the change is pushed." {
		t.Fatalf("result %+v", st.Result)
	}
}

func TestAMessageTheCLITakesAfterItsResultGetsATurnOfItsOwn(t *testing.T) {
	w := newWorld(t)
	steered := filepath.Join(t.TempDir(), "steer")
	t.Setenv("FAKE_STEER", steered)
	run := w.run("01late", protocol.Work, "steerlate please")
	w.fake.Steer(run.ID, protocol.Steer{ID: "01comment", Author: "Mara", Body: "One more thing."})
	if _, status := w.execute(run); status != protocol.Succeeded {
		t.Fatalf("status %q\n%s", status, w.log.String())
	}
	got, _ := os.ReadFile(steered)
	lines := strings.Split(strings.TrimSpace(string(got)), "\n")
	// at the first result the message was written, not taken: standard input stayed open for the second turn
	if len(lines) != 2 || !strings.Contains(lines[0], "One more thing.") || lines[1] != "eof" {
		t.Fatalf("stdin of the cli:\n%s", got)
	}
	st := w.fake.State(run.ID)
	if *st.Result.Summary != "late turn" || !slices.Equal(st.Steered, []string{"01comment"}) {
		t.Fatalf("result %q confirmed %v", *st.Result.Summary, st.Steered)
	}
}

func TestALightRunIsNeverSteered(t *testing.T) {
	w := newWorld(t)
	w.x.Repos = nil
	run := w.run("01light", lightWork, "answer", func(r *protocol.Run) { r.Thread = nil })
	w.fake.Steer(run.ID, protocol.Steer{ID: "01comment", Author: "Mara", Body: "hi"})
	if _, status := w.execute(run); status != protocol.Succeeded {
		t.Fatal(status)
	}
	args, _ := os.ReadFile(w.args)
	if st := w.fake.State(run.ID); st.SteerAsked || len(st.Steered) != 0 || strings.Contains(string(args), "--input-format") {
		t.Fatalf("a light run was steered: %+v %s", st, args)
	}
}

func TestLightComesFromTheClaimNotFromTheKind(t *testing.T) {
	w := newWorld(t)
	counter := filepath.Join(t.TempDir(), "hooks")
	hooks := func(r *protocol.Run) {
		r.Thread.ID = "strand"
		r.SetupCommand = str("echo setup >> " + counter)
		r.StopCommand = str("echo stop >> " + counter)
	}
	// work werkbuch hands as light: no setup, no stop, reading tools only
	w.execute(w.run("01task", protocol.Work, "answer", hooks, func(r *protocol.Run) { r.Light = true }))
	args, _ := os.ReadFile(w.args)
	if !strings.Contains(string(args), "dontAsk") || strings.Contains(string(args), "bypassPermissions") {
		t.Fatalf("a light task got writing tools: %s", args)
	}
	if data, _ := os.ReadFile(counter); len(data) != 0 {
		t.Fatalf("hooks ran for a light task: %q", data)
	}
	// an answer werkbuch hands as one that writes: set up, stopped, writing tools
	w.execute(w.run("01comment", lightWork, "answer", hooks, func(r *protocol.Run) { r.Light = false }))
	args, _ = os.ReadFile(w.args)
	if !strings.Contains(string(args), "bypassPermissions") {
		t.Fatalf("a comment that writes got reading tools: %s", args)
	}
	if data, _ := os.ReadFile(counter); string(data) != "setup\nstop\n" {
		t.Fatalf("hooks of a comment that writes: %q", data)
	}
}
