@mod @mod_kupuhou
Feature: Teachers sort the Kupu Hou reports
  In order to find the words and learners that need attention
  As a teacher
  I need to sort the report tables by their columns

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Tia       | Teacher  | teacher1@example.com |
      | student1 | Sam       | Student  | student1@example.com |
    And the following "courses" exist:
      | fullname     | shortname | summary |
      | Kupu course  | KUPUC1    |         |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | KUPUC1 | editingteacher |
      | student1 | KUPUC1 | student        |
    And the following "activities" exist:
      | activity | name          | course | idnumber |
      | kupuhou  | Kupu practice | KUPUC1 | KUPU1    |
    And the following "mod_kupuhou > cards" exist:
      | activity | word  | alttext | options | correctoption |
      | KUPU1    | ngeru | A cat   | 3       | 1             |
      | KUPU1    | manu  | A bird  | 3       | 1             |
    And the following "mod_kupuhou > publications" exist:
      | activity |
      | KUPU1    |

  Scenario: Clicking a heading of the card report sorts it, and clicking again reverses it
    Given I am on the "KUPU1" "Activity" page logged in as "teacher1"
    And I navigate to "Reports" in current page administration
    And I click on "Cards" "link" in the ".mod-kupuhou-report-nav" "css_element"
    And "ngeru" "text" should appear before "manu" "text" in the ".mod-kupuhou-report-table" "css_element"
    When I click on "Word or phrase" "link" in the ".mod-kupuhou-report-table" "css_element"
    Then "manu" "text" should appear before "ngeru" "text" in the ".mod-kupuhou-report-table" "css_element"
    And I click on "Word or phrase" "link" in the ".mod-kupuhou-report-table" "css_element"
    And "ngeru" "text" should appear before "manu" "text" in the ".mod-kupuhou-report-table" "css_element"
