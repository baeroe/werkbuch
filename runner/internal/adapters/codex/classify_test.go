package codex

import (
	"bufio"
	"os"
	"testing"
	"time"
)

// The fixtures are real output of Codex 0.172.0 (`codex exec --json`) against a fake API on 127.0.0.1 without retries
// of its own; network.jsonl is the start of a run without a connection (Codex waits for the net until its time limit).
func TestClassify(t *testing.T) {
	for name, transient := range map[string]bool{
		"500": true, "529": true, "429": true, "usage_limit": true, "network": true,
		"unknown_model": false, "no_login": false,
	} {
		f, err := os.Open("testdata/" + name + ".jsonl")
		if err != nil {
			t.Fatal(err)
		}
		s := Adapter{}.Stream()
		sc := bufio.NewScanner(f)
		for sc.Scan() {
			s.Feed(sc.Bytes())
		}
		f.Close()
		if o := s.Outcome(); !o.IsError || o.Transient != transient {
			t.Errorf("%s: %+v", name, o)
		}
	}

	berlin, _ := time.LoadLocation("Europe/Berlin")
	now := time.Date(2026, 12, 1, 12, 0, 0, 0, berlin)
	limit := "You’ve hit your usage limit. Upgrade to Pro (https://chatgpt.com/explore/pro), visit https://chatgpt.com/settings/usage to purchase more credits or try again at "
	for text, want := range map[string]time.Time{
		limit + "12:59 PM.":              time.Date(2026, 12, 1, 12, 59, 0, 0, berlin),
		limit + "9:05 AM.":               time.Date(2026, 12, 2, 9, 5, 0, 0, berlin), // past today: tomorrow
		limit + "Dec 3rd, 2026 3:04 PM.": time.Date(2026, 12, 3, 15, 4, 0, 0, berlin),
	} {
		ok, at := Classify(text, now)
		if !ok || at == nil || !at.Equal(want) {
			t.Errorf("%q: %v %v", text, ok, at)
		}
	}
	if ok, at := Classify("You’ve hit your usage limit.", now); !ok || at != nil {
		t.Errorf("a limit without a time: %v %v", ok, at)
	}
	if ok, at := Classify(limit+"Foo 3rd, 2026 3:04 PM.", now); !ok || at != nil {
		t.Errorf("an unreadable date: %v %v", ok, at)
	}
}
