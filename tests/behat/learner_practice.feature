@mod @mod_kupuhou @javascript
Feature: Learners practise Kupu Hou cards
  In order to learn new words by listening
  As a student
  I need to choose the matching recording on each card, finish the session and see the summary

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | student1 | Sam       | Student  | student1@example.com |
      | teacher1 | Tia       | Teacher  | teacher1@example.com |
    And the following "courses" exist:
      | fullname     | shortname | summary |
      | Kupu course  | KUPUC1    |         |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | student1 | KUPUC1 | student        |
      | teacher1 | KUPUC1 | editingteacher |
    And the following "activities" exist:
      | activity | name          | course | idnumber | showwordcards |
      | kupuhou  | Kupu practice | KUPUC1 | KUPU1    | 1             |
    And the following "mod_kupuhou > cards" exist:
      | activity | word  | alttext | options | correctoption | transcripts         |
      | KUPU1    | ngeru | A cat   | 2       | 1             | right one,wrong one |
      | KUPU1    | manu  | A bird  | 2       | 2             | wrong two,right two |
    And the following "mod_kupuhou > publications" exist:
      | activity |
      | KUPU1    |

  Scenario: A student answers wrongly, then rightly, finishes and sees the summary
    Given I am on the "KUPU1" "Activity" page logged in as "student1"
    When I press "Start practice"
    Then I should see "1 / 2"
    And the "Next" "button" should be disabled
    And I click on "wrong one" "text" in the "[data-region='card']" "css_element"
    And I press "Submit"
    And I should see "Not this one"
    And I click on "right one" "text" in the "[data-region='card']" "css_element"
    And I press "Submit"
    And I should see "Correct!"
    And I press "Next"
    And I should see "2 / 2"
    And I click on "right two" "text" in the "[data-region='card']" "css_element"
    And I press "Submit"
    And I should see "Correct!"
    And I press "Finish"
    And I should see "Session finished: 2 of 2 words matched, 1 right first time."
    And I should see "Kupu practice: all the words"
    And I should see "Practise difficult words (1)"

  Scenario: A teacher previews without recording anything
    Given I am on the "KUPU1" "Activity" page logged in as "teacher1"
    When I press "Preview as a learner"
    Then I should see "Preview" in the ".kupuhou-preview-badge" "css_element"
    And I should see "1 / 2"

  Scenario: With "Move on after a correct answer", a correct answer opens the next card and the last one the summary
    Given the following "activities" exist:
      | activity | name          | course | idnumber | showwordcards | autoadvance |
      | kupuhou  | Kupu onwards  | KUPUC1 | KUPU2    | 1             | 1           |
    And the following "mod_kupuhou > cards" exist:
      | activity | word  | alttext | options | correctoption | transcripts         |
      | KUPU2    | ngeru | A cat   | 2       | 1             | right one,wrong one |
      | KUPU2    | manu  | A bird  | 2       | 2             | wrong two,right two |
    And the following "mod_kupuhou > publications" exist:
      | activity |
      | KUPU2    |
    And I am on the "KUPU2" "Activity" page logged in as "student1"
    When I press "Start practice"
    And I should see "1 / 2"
    And I click on "wrong one" "text" in the "[data-region='card']" "css_element"
    And I press "Submit"
    And I should see "Not this one"
    And I should see "1 / 2"
    And I click on "right one" "text" in the "[data-region='card']" "css_element"
    And I press "Submit"
    Then I should see "2 / 2"
    And I click on "right two" "text" in the "[data-region='card']" "css_element"
    And I press "Submit"
    And I should see "Session finished: 2 of 2 words matched, 1 right first time."
    And I should see "Kupu onwards: all the words"
